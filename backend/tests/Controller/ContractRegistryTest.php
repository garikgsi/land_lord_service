<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessToken;
use App\Entity\Contract;
use App\Entity\LandLord;
use App\Entity\Ownership;
use App\Entity\RentalObject;
use App\Entity\Renter;
use App\Entity\Space;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ContractRegistryTest extends WebTestCase
{
    use CreatesSignedContract;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $token;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        if (!str_ends_with($this->em->getConnection()->getDatabase(), '_test')) {
            throw new \LogicException('A separate test database is required.');
        }
        $this->em->getConnection()->beginTransaction();
        $this->token = $this->token(['ROLE_ADMIN']);
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    private function token(array $roles): string
    {
        $user = new User(bin2hex(random_bytes(8)).'@property.test');
        $user->setRoles($roles);
        $user->setActive(true);
        $token = bin2hex(random_bytes(32));
        $this->em->persist($user);
        $this->em->persist(new AccessToken($user, $token, new \DateTimeImmutable('+1 hour')));
        $this->em->flush();

        return $token;
    }

    private function call(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token)], content: null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function input(array $changes = []): array
    {
        $landLord = new LandLord('Owner');
        $object = new RentalObject($landLord, '100', 'Object', 'Address');
        $renter = new Renter($this->em->find(Ownership::class, 2), 'ИП Арендатор');
        foreach ([$landLord, $object, $renter] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return array_replace([
            'objectId' => $object->getId(), 'renterId' => $renter->getId(), 'contractTypeId' => 1,
            'contractNum' => 'N-1', 'contractDate' => date('Y-m-d'), 'expiryDate' => date('Y-m-d', strtotime('+10 days')),
            'square' => '40', 'monthlyPayment' => '12345.67890123456789', 'securityPayment' => '0',
        ], $changes);
    }

    public function testObjectSpacesHistoryListsActiveFirstThenDescendingIds(): void
    {
        $input = $this->input(['contractDate' => date('Y-m-d'), 'expiryDate' => date('Y-m-d')]);
        $first = $this->createSignedContract($input);
        $expired = $this->createSignedContract(array_replace($input, [
            'contractDate' => date('Y-m-d', strtotime('-10 days')),
            'expiryDate' => date('Y-m-d', strtotime('-1 day')),
        ]));
        $cancelled = $this->createSignedContract($input);
        $this->call('PUT', '/api/contracts/'.$cancelled['id'].'/annulment', [
            'annulmentDate' => date('Y-m-d', strtotime('-1 day')),
        ]);
        $reserved = $this->createSignedContract(array_replace($input, [
            'contractDate' => date('Y-m-d', strtotime('+1 day')),
            'expiryDate' => date('Y-m-d', strtotime('+10 days')),
        ]));
        $list = $this->call('GET', '/api/objects/'.$input['objectId'].'/spaces');

        self::assertSame(
            [
                [$reserved['space']['id'], true, $reserved['space']['name'], '40'],
                [$first['space']['id'], true, $first['space']['name'], '40'],
                [$cancelled['space']['id'], false, $cancelled['space']['name'], '40'],
                [$expired['space']['id'], false, $expired['space']['name'], '40'],
            ],
            array_map(static fn (array $space): array => [$space['id'], $space['active'], $space['name'], $space['square']], $list['items'])
        );
    }

    public function testFirstContractCreatesSpaceWithRenterNameAndExactMoney(): void
    {
        $input = $this->input(['square' => '40.1234567890123456789']);
        $created = $this->createSignedContract($input);
        $status = $this->client->getResponse()->getStatusCode();
        $this->em->clear();
        $read = $this->call('GET', '/api/contracts/'.$created['id']);
        $spaces = $this->call('GET', '/api/objects/'.$input['objectId'].'/spaces');

        self::assertSame(
            [201, '40.1234567890123456789 кв.м ИП Арендатор', $input['monthlyPayment'], 1, '40.1234567890123456789', '59.8765432109876543211', true],
            [$status, $read['space']['name'], $read['monthlyPayment'], $spaces['total'], $spaces['occupiedSquare'], $spaces['availableSquare'], $read['space']['active']]
        );
    }

    public function testTwoEqualAreasAreBothCountedAndFutureFirstContractReservesImmediately(): void
    {
        $input = $this->input(['contractDate' => date('Y-m-d', strtotime('+2 days'))]);
        $this->createSignedContract($input);
        $this->createSignedContract($input);
        $spaces = $this->call('GET', '/api/objects/'.$input['objectId'].'/spaces');

        self::assertSame([2, '80', '20'], [$spaces['total'], $spaces['occupiedSquare'], $spaces['availableSquare']]);
    }

    public function testAreaFreeContractUsesZeroAndDoesNotReserveAnAlreadyOccupiedObject(): void
    {
        $input = $this->input(['square' => '100', 'isSigned' => false]);
        $this->call('POST', '/api/contracts', $input);
        self::assertResponseStatusCodeSame(201);
        $input['contractTypeId'] = 2;
        unset($input['square']);
        $created = $this->call('POST', '/api/contracts', $input);
        self::assertResponseStatusCodeSame(201);
        self::assertFalse($created['contractType']['usesArea']);
        self::assertSame('0', $created['space']['square']);
        $changed = $this->call('PUT', '/api/contracts/'.$created['id'], [...$input, 'square' => 'invalid']);
        self::assertResponseIsSuccessful();
        self::assertSame('0', $changed['space']['square']);
        $spaces = $this->call('GET', '/api/objects/'.$input['objectId'].'/spaces');
        self::assertSame(['100', '0'], [$spaces['occupiedSquare'], $spaces['availableSquare']]);
    }

    public function testLawyerCanChangeAreaForATypeWithoutContractsAndAdminCannot(): void
    {
        $lawyer = $this->token(['ROLE_LAWYER']);
        $type = $this->call('POST', '/api/contract-types', ['name' => 'Custom type']);
        self::assertResponseStatusCodeSame(201);
        $path = '/api/contract-types/'.$type['id'];
        $updated = $this->call('PUT', $path, ['name' => 'Custom type', 'usesArea' => true], $lawyer);
        self::assertResponseIsSuccessful();
        self::assertTrue($updated['usesArea']);
        self::assertFalse($updated['areaLocked']);
        $this->call('PUT', $path, ['name' => 'Custom type', 'usesArea' => false]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSuperAdministratorCanEnableAreaOnCreationAndChangeItForAnUnusedType(): void
    {
        $superAdmin = $this->token(['ROLE_SUPER_ADMIN']);
        $type = $this->call('POST', '/api/contract-types', ['name' => 'Area type', 'usesArea' => true], $superAdmin);
        self::assertResponseStatusCodeSame(201);
        self::assertTrue($type['usesArea']);
        $updated = $this->call('PUT', '/api/contract-types/'.$type['id'], ['name' => 'Area type', 'usesArea' => false], $superAdmin);
        self::assertResponseIsSuccessful();
        self::assertFalse($updated['usesArea']);
    }

    public function testDeletedContractStillLocksTheAreaSetting(): void
    {
        $lawyer = $this->token(['ROLE_LAWYER']);
        $type = $this->call('POST', '/api/contract-types', ['name' => 'Custom type'], $lawyer);
        self::assertResponseStatusCodeSame(201);
        $created = $this->call('POST', '/api/contracts', $this->input([
            'contractTypeId' => $type['id'], 'isSigned' => false,
        ]));
        self::assertResponseStatusCodeSame(201);
        $this->client->request('DELETE', '/api/contracts/'.$created['id'], server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ]);
        self::assertResponseStatusCodeSame(204);
        $path = '/api/contract-types/'.$type['id'];
        self::assertTrue($this->call('GET', $path)['areaLocked']);
        $this->call('PUT', $path, ['name' => 'Custom type', 'usesArea' => true], $lawyer);
        self::assertResponseStatusCodeSame(409);
    }

    public function testNextContractKeepsSpaceAndDoesNotCountItsAreaTwice(): void
    {
        $input = $this->input();
        $first = $this->createSignedContract($input);
        $input['previousContractId'] = $first['id'];
        $input['contractDate'] = date('Y-m-d', strtotime('+11 days'));
        $input['expiryDate'] = date('Y-m-d', strtotime('+20 days'));
        unset($input['square']);
        $next = $this->createSignedContract($input);
        $status = $this->client->getResponse()->getStatusCode();
        $spaces = $this->call('GET', '/api/objects/'.$input['objectId'].'/spaces');

        self::assertSame([201, $first['space']['id'], 1, '40', false], [$status, $next['space']['id'], $spaces['total'], $spaces['occupiedSquare'], $this->call('GET', '/api/contracts/'.$first['id'])['canRecontract']]);
    }

    #[DataProvider('invalidContracts')]
    public function testInvalidContractNeverLeavesAnOrphanSpace(array $changes, string $field): void
    {
        $body = $this->call('POST', '/api/contracts', $this->input($changes));

        self::assertSame([422, true, 0, 0], [$this->client->getResponse()->getStatusCode(), isset($body['errors'][$field]), $this->em->getRepository(Space::class)->count([]), $this->em->getRepository(Contract::class)->count([])]);
    }

    public static function invalidContracts(): iterable
    {
        yield [['contractNum' => ' '], 'contractNum'];
        yield [['monthlyPayment' => '-1'], 'monthlyPayment'];
        yield [['monthlyPayment' => ''], 'monthlyPayment'];
        yield [['securityPayment' => '-1'], 'securityPayment'];
        yield [['square' => null], 'square'];
        yield [['square' => '0'], 'square'];
        yield [['square' => '-1'], 'square'];
        yield [['renterId' => 2147483647], 'renterId'];
        yield [['contractTypeId' => 2147483647], 'contractTypeId'];
        yield [['contractDate' => '2026-02-30'], 'contractDate'];
        yield [['expiryDate' => '2000-01-01'], 'expiryDate'];
        yield [['increaseDate' => '2026-12-01'], 'increaseDate'];
    }

    public function testNoGapAndNoSharedBoundaryForNextContract(): void
    {
        $input = $this->input();
        $first = $this->createSignedContract($input);
        $input['previousContractId'] = $first['id'];
        $input['contractDate'] = $input['expiryDate'];
        $input['expiryDate'] = date('Y-m-d', strtotime('+20 days'));
        $body = $this->postSignedContract($input);

        self::assertSame([422, true, 1], [$this->client->getResponse()->getStatusCode(), isset($body['errors']['contractDate']), $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM spaces')]);
    }

    public function testAnnulmentTodayIsInclusiveAndPastAnnulmentFreesArea(): void
    {
        $input = $this->input(['contractDate' => date('Y-m-d', strtotime('-3 days'))]);
        $first = $this->createSignedContract($input);
        $today = $this->call('PUT', '/api/contracts/'.$first['id'].'/annulment', ['annulmentDate' => date('Y-m-d')]);
        $yesterday = $this->call('PUT', '/api/contracts/'.$first['id'].'/annulment', ['annulmentDate' => date('Y-m-d', strtotime('-1 day'))]);
        $spaces = $this->call('GET', '/api/objects/'.$input['objectId'].'/spaces');

        self::assertSame([true, false, '0', '100'], [$today['space']['active'], $yesterday['space']['active'], $spaces['occupiedSquare'], $spaces['availableSquare']]);
    }

    public function testCancelledBeforeStartNeverOccupiesSpace(): void
    {
        $first = $this->createSignedContract($this->input(['contractDate' => date('Y-m-d', strtotime('+2 days'))]));
        $cancelled = $this->call('PUT', '/api/contracts/'.$first['id'].'/annulment', ['annulmentDate' => date('Y-m-d')]);

        self::assertSame(['cancelled', false, 1], [$cancelled['status'], $cancelled['space']['active'], $this->em->getRepository(Contract::class)->count([])]);
    }

    public function testExpiredSpaceCannotBeReused(): void
    {
        $input = $this->input(['contractDate' => date('Y-m-d', strtotime('-10 days')), 'expiryDate' => date('Y-m-d', strtotime('-2 days'))]);
        $first = $this->createSignedContract($input);
        $input['previousContractId'] = $first['id'];
        $input['contractDate'] = date('Y-m-d', strtotime('-1 day'));
        $input['expiryDate'] = date('Y-m-d', strtotime('+2 days'));
        $body = $this->postSignedContract($input);

        self::assertSame([422, true], [$this->client->getResponse()->getStatusCode(), isset($body['errors']['previousContractId'])]);
    }

    public function testContractEditsPreserveSpaceAndSpaceCanBeRenamed(): void
    {
        $input = $this->input();
        $created = $this->createSignedContract($input);
        $input['contractNum'] = 'Corrected';
        $input['monthlyPayment'] = '999.1234567890123456789';
        $updated = $this->call('PUT', '/api/contracts/'.$created['id'], $input);
        $renamed = $this->call('PUT', '/api/spaces/'.$created['space']['id'], ['name' => 'Новое название']);

        self::assertSame(['Corrected', $input['monthlyPayment'], $created['space']['id'], 'Новое название', '40'], [$updated['contractNum'], $updated['monthlyPayment'], $updated['space']['id'], $renamed['name'], $renamed['square']]);
    }

    public function testReadOnlyRolesCanReadButCannotCreateOrAnnul(): void
    {
        $input = $this->input();
        $created = $this->createSignedContract($input);
        $director = $this->token(['ROLE_DIRECTOR']);
        $this->call('GET', '/api/contracts/'.$created['id'], token: $director);
        $read = $this->client->getResponse()->getStatusCode();
        $this->call('POST', '/api/contracts', $input, $director);
        $create = $this->client->getResponse()->getStatusCode();
        $this->call('PUT', '/api/contracts/'.$created['id'].'/annulment', ['annulmentDate' => date('Y-m-d')], $director);

        self::assertSame([200, 403, 403], [$read, $create, $this->client->getResponse()->getStatusCode()]);
    }

    public function testRegistryFiltersAndNoPhysicalDeletion(): void
    {
        $input = $this->input();
        $created = $this->createSignedContract($input);
        $matching = $this->call('GET', '/api/contracts?objectId='.$input['objectId'].'&expiryFrom='.$input['expiryDate'].'&expiryTo='.$input['expiryDate']);
        $empty = $this->call('GET', '/api/contracts?objectId='.$input['objectId'].'&expiryTo=2000-01-01');
        $this->call('DELETE', '/api/contracts/'.$created['id']);

        self::assertSame([1, 0, 409, 1], [$matching['total'], $empty['total'], $this->client->getResponse()->getStatusCode(), $this->em->getRepository(Contract::class)->count([])]);
    }

    #[DataProvider('rentalPeriodFilters')]
    public function testRegistryPeriodIncludesAnyOverlappingRentalDay(?string $from, ?string $to, ?string $annulment, int $expected): void
    {
        $input = $this->input(['contractDate' => '2026-11-01', 'expiryDate' => '2026-12-31']);
        $created = $this->createSignedContract($input);
        if (null !== $annulment) {
            $this->call('PUT', '/api/contracts/'.$created['id'].'/annulment', ['annulmentDate' => $annulment]);
        }
        $params = array_filter(['objectId' => $input['objectId'], 'expiryFrom' => $from, 'expiryTo' => $to], static fn ($value) => null !== $value);
        $result = $this->call('GET', '/api/contracts?'.http_build_query($params));

        self::assertSame($expected, $result['total']);
    }

    public static function rentalPeriodFilters(): iterable
    {
        yield 'selected period inside contract' => ['2026-11-24', '2026-12-06', null, 1];
        yield 'contract inside selected period' => ['2026-10-01', '2027-01-01', null, 1];
        yield 'overlap at rental start' => ['2026-10-25', '2026-11-05', null, 1];
        yield 'overlap at rental end' => ['2026-12-25', '2027-01-05', null, 1];
        yield 'start day included' => ['2026-11-01', '2026-11-01', null, 1];
        yield 'end day included' => ['2026-12-31', '2026-12-31', null, 1];
        yield 'entirely before contract' => ['2026-10-01', '2026-10-31', null, 0];
        yield 'entirely after contract' => ['2027-01-01', '2027-02-01', null, 0];
        yield 'open beginning' => [null, '2026-11-24', null, 1];
        yield 'open end' => ['2026-11-24', null, null, 1];
        yield 'annulled before selected period' => ['2026-11-24', '2026-12-06', '2026-11-23', 0];
        yield 'annulment day included' => ['2026-11-23', '2026-11-23', '2026-11-23', 1];
        yield 'cancelled before rental start' => ['2026-10-01', '2027-01-01', '2026-10-31', 0];
    }

    public function testRenterCanHaveNoInnButSuppliedInnIsUnique(): void
    {
        $first = $this->call('POST', '/api/renters', ['name' => 'First', 'ownershipId' => 2]);
        $changed = $this->call('PUT', '/api/renters/'.$first['id'], ['name' => 'First', 'ownershipId' => 2, 'inn' => '123456789012']);
        $duplicate = $this->call('POST', '/api/renters', ['name' => 'Second', 'ownershipId' => 2, 'inn' => '123456789012']);

        self::assertSame([null, '123456789012', 422, true], [$first['inn'], $changed['inn'], $this->client->getResponse()->getStatusCode(), isset($duplicate['errors']['inn'])]);
    }

    public function testRenewalIndexationCanBeEditedDirectlyOnSignedContract(): void
    {
        $input = $this->input(['contractDate' => date('Y-m-d', strtotime('+1 month')), 'expiryDate' => date('Y-m-d', strtotime('+1 year'))]);
        $created = $this->createSignedContract($input);
        self::assertTrue($created['isSigned']);
        $path = '/api/contracts/'.$created['id'];

        $this->call('PUT', $path, [...$input, 'indexationOnRenewal' => true], $this->token(['ROLE_DIRECTOR']));
        self::assertResponseStatusCodeSame(403);
        foreach ([[true, $this->token(['ROLE_LAWYER'])], [false, $this->token]] as [$flag, $token]) {
            $this->call('PUT', $path, [...$input, 'indexationOnRenewal' => $flag], $token);
            self::assertResponseIsSuccessful();
            $saved = $this->call('GET', $path);
            self::assertSame($flag, $saved['indexationOnRenewal']);
            self::assertSame($input['monthlyPayment'], $saved['monthlyPayment']);
        }
        $history = $this->call('GET', $path.'/history');
        self::assertSame([false, true, false], array_column(array_column($history['items'], 'nextData'), 'indexationOnRenewal'));
    }

    public function testSignedExpiryDateCanBeEditedAndKeepsItsHistory(): void
    {
        $input = $this->input(['contractDate' => '2099-03-01', 'expiryDate' => '2099-03-31']);
        $created = $this->createSignedContract($input);
        self::assertTrue($created['isSigned']);
        $path = '/api/contracts/'.$created['id'];
        $lawyer = $this->token(['ROLE_LAWYER']);

        $this->call('PUT', $path, [...$input, 'expiryDate' => '2099-02-28'], $lawyer);
        self::assertResponseStatusCodeSame(422);
        $this->call('PUT', $path, [...$input, 'expiryDate' => '2099-04-30'], $lawyer);
        self::assertResponseIsSuccessful();
        self::assertSame('2099-04-30', $this->call('GET', $path)['expiryDate']);
        $history = $this->call('GET', $path.'/history');
        self::assertSame(['2099-04-30', '2099-03-31'], array_column(array_column($history['items'], 'nextData'), 'expiryDate'));
    }

    public function testSignedContractAreaCanShrinkAndGrowUpToTheRemainingCapacity(): void
    {
        $start = new \DateTimeImmutable('first day of +2 months');
        $input = $this->input(['contractDate' => $start->format('Y-m-d'), 'expiryDate' => $start->modify('+1 year')->format('Y-m-d')]);
        $created = $this->createSignedContract($input);
        $this->createSignedContract([...$input, 'square' => '30']);
        $path = '/api/contracts/'.$created['id'];

        foreach (['20.25', '70'] as $square) {
            $saved = $this->call('PUT', $path, [...$input, 'square' => $square]);
            self::assertSame([$square, $input['monthlyPayment'], $created['space']['id']], [$saved['space']['square'], $saved['monthlyPayment'], $saved['space']['id']]);
        }

        $history = $this->call('GET', $path.'/history');
        self::assertSame(['70', '20.25', '40'], array_column(array_column($history['items'], 'nextData'), 'square'));

        $body = $this->call('PUT', $path, [...$input, 'square' => '70.0001', 'contractNum' => 'rejected']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertArrayHasKey('square', $body['errors']);
        $saved = $this->call('GET', $path);
        self::assertSame(['70', $input['contractNum']], [$saved['space']['square'], $saved['contractNum']]);
    }

    public function testAnnulmentCannotCreateGapBeforeAlreadySignedSuccessor(): void
    {
        $input = $this->input();
        $created = $this->createSignedContract($input);
        $input['previousContractId'] = $created['id'];
        $input['contractDate'] = date('Y-m-d', strtotime('+11 days'));
        $input['expiryDate'] = date('Y-m-d', strtotime('+20 days'));
        $this->createSignedContract($input);
        $this->call('PUT', '/api/contracts/'.$created['id'].'/annulment', ['annulmentDate' => date('Y-m-d', strtotime('+5 days'))]);

        self::assertSame([409, null], [$this->client->getResponse()->getStatusCode(), $this->em->getConnection()->fetchOne('SELECT annulment_date FROM contracts WHERE id = ?', [$created['id']])]);
    }

    public function testFilesArePrivateDownloadsAndOnlyWritersCanDelete(): void
    {
        $created = $this->call('POST', '/api/contracts', $this->input(['isSigned' => false]));
        $temporary = tempnam(sys_get_temp_dir(), 'contract-test-');
        file_put_contents($temporary, '<?php echo "not executable";');
        $this->client->request('POST', '/api/contracts/'.$created['id'].'/files', files: [
            'file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($temporary, 'договор.php', 'text/plain', test: true),
        ], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        $uploadStatus = $this->client->getResponse()->getStatusCode();
        $file = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $stored = static::getContainer()->get(\App\Service\FileableService::class)->path($this->em->find(\App\Entity\Fileable::class, $file['id']));
        $director = $this->token(['ROLE_DIRECTOR']);
        try {
            $this->client->request('GET', '/api/contract-files/'.$file['id'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$director]);
            $type = $this->client->getResponse()->headers->get('Content-Type');
            $attachment = str_starts_with($this->client->getResponse()->headers->get('Content-Disposition'), 'attachment;');
            $this->call('DELETE', '/api/contract-files/'.$file['id'], token: $director);
            $denied = $this->client->getResponse()->getStatusCode();
            $this->client->request('DELETE', '/api/contract-files/'.$file['id'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
            self::assertResponseStatusCodeSame(204);
            $path = '/api/contract-files/'.$file['id'];
            self::assertCount(0, $this->call('GET', '/api/contracts/'.$created['id'].'/files')['items']);
            self::assertTrue($this->call('GET', '/api/contracts/'.$created['id'].'/files?showDeleted=1')['items'][0]['isDeleted']);
            $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$director]);
            self::assertResponseIsSuccessful();
            $this->client->request('POST', $path.'/restore', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
            self::assertResponseStatusCodeSame(204);
            $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$director]);
            self::assertResponseIsSuccessful();
            self::assertSame('<?php echo "not executable";', file_get_contents($this->client->getResponse()->getFile()->getPathname()));
        } finally {
            if (is_file($stored)) {
                unlink($stored);
            }
        }

        self::assertSame([201, 'договор.php', 'application/octet-stream', true, 403], [$uploadStatus, $file['name'], $type, $attachment, $denied]);
    }

    public function testOversizedFileIsRejected(): void
    {
        $created = $this->call('POST', '/api/contracts', $this->input(['isSigned' => false]));
        $temporary = tempnam(sys_get_temp_dir(), 'contract-size-test-');
        $stream = fopen($temporary, 'w');
        ftruncate($stream, 20 * 1024 * 1024 + 1);
        fclose($stream);
        try {
            $this->client->request('POST', '/api/contracts/'.$created['id'].'/files', files: [
                'file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($temporary, 'large.bin', test: true),
            ], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        } finally {
            @unlink($temporary);
        }

        self::assertSame([422, 0], [$this->client->getResponse()->getStatusCode(), $this->em->getRepository(\App\Entity\Fileable::class)->count(['entityType' => 'contracts', 'entityId' => (string) $created['id']])]);
    }
}
