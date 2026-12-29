<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessToken;
use App\Entity\LandLord;
use App\Entity\Meter;
use App\Entity\ObjectMeter;
use App\Entity\RentalObject;
use App\Entity\Unity;
use App\Entity\User;
use App\Notification\NotificationKind;
use App\Service\MeterNotificationService;
use App\Service\NotificationTypeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class NotificationTypeTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        if (!str_ends_with($this->em->getConnection()->getDatabase(), '_test')) { throw new \LogicException('Test database required.'); }
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    private function user(array $roles): User
    {
        $user = new User(bin2hex(random_bytes(8)).'@settings.test');
        $user->setRoles($roles);
        $user->setActive(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function call(string $method, string $path, ?User $user, ?array $body = null): int
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($user) {
            $token = bin2hex(random_bytes(32));
            $this->em->persist(new AccessToken($this->em->find(User::class, $user->getId()), $token, new \DateTimeImmutable('+1 hour')));
            $this->em->flush();
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request($method, $path, server: $headers, content: null === $body ? null : json_encode((object) $body, JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    public function testSeededTypesUseAgreedDaysAndRoles(): void
    {
        $rows = static::getContainer()->get(NotificationTypeService::class)->list()['items'];
        $rows = array_values(array_filter($rows, static fn (array $row): bool => NotificationKind::MeterVerification->value !== $row['id']));
        self::assertSame([-1, 1, 2, 3, 4, 5], array_column($rows, 'id'));
        self::assertSame(array_fill(0, 6, null), array_column($rows, 'contractTypeId'));
        self::assertSame([7, 30, 30, 7, 30, 7], array_column($rows, 'days'));
        self::assertSame([
            ['ROLE_ACCOUNTANT'], ['ROLE_LAWYER'], ['ROLE_LAWYER'],
            ['ROLE_TECHNICIAN'], ['ROLE_LAWYER'], ['ROLE_LAWYER', 'ROLE_DIRECTOR'],
        ], array_column($rows, 'roles'));
        self::assertSame(array_fill(0, 6, true), array_column($rows, 'isActive'));
        self::assertSame([null, 'contract.expiry', 'contract.indexation', null, null, null], array_column($rows, 'event'));
        self::assertSame('Оплата имущественного начисления', $rows[0]['name']);
        self::assertSame('Начавшийся неподписанный договор', $rows[5]['name']);
    }

    public function testVerificationTypeUsesStandardSettingsEndpoint(): void
    {
        $types = static::getContainer()->get(NotificationTypeService::class);
        $kind = NotificationKind::MeterVerification;
        if (null === $types->configuration($kind)) {
            self::markTestSkipped('Apply Version20261229120000 to the test database first.');
        }

        $admin = $this->user(['ROLE_ADMIN']);
        $path = '/api/notification-types/'.$kind->value;
        self::assertSame(200, $this->call('GET', $path, $admin));
        $type = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['Поверка счётчика', 30, ['ROLE_TECHNICIAN'], true, 'lead'], [
            $type['name'], $type['days'], $type['roles'], $type['isActive'], $type['timing'],
        ]);
        $edit = ['name' => $type['name'], 'days' => 12, 'roles' => ['ROLE_DIRECTOR'], 'isActive' => true];
        self::assertSame(200, $this->call('PUT', $path, $admin, $edit));
        $updated = $types->configuration($kind);
        self::assertSame([12, ['ROLE_DIRECTOR']], [$updated->getDays(), $updated->getRoles()]);
    }

    public function testDirectorCanViewSettingsAndOnlyAdministratorsCanWrite(): void
    {
        $statuses = [];
        $body = ['name' => 'Settings', 'days' => 0, 'roles' => [], 'isActive' => false];
        foreach ([['ROLE_ADMIN'], ['ROLE_SUPER_ADMIN'], ['ROLE_DIRECTOR'], ['ROLE_LAWYER'], ['ROLE_TECHNICIAN']] as $roles) {
            $user = $this->user($roles);
            $statuses[] = $this->call('GET', '/api/notification-types', $user);
            $statuses[] = $this->call('PUT', '/api/notification-types/3', $user, $body);
        }
        $statuses[] = $this->call('GET', '/api/notification-types', null);
        self::assertSame([200, 200, 200, 200, 200, 403, 403, 403, 403, 403, 401], $statuses);
    }

    public function testAdministratorCanCreateAndEditContractNotification(): void
    {
        $admin = $this->user(['ROLE_ADMIN']);
        $director = $this->user(['ROLE_DIRECTOR']);
        $path = '/api/notification-types';
        $input = ['name' => 'Окончание договора юрадреса', 'days' => 3, 'roles' => ['ROLE_LAWYER'], 'contractTypeId' => 2, 'event' => 'contract.expiry'];
        self::assertSame(403, $this->call('POST', $path, $director, $input));
        self::assertSame(422, $this->call('POST', $path, $admin, [...$input, 'event' => null]));
        self::assertSame(422, $this->call('POST', $path, $admin, [...$input, 'contractTypeId' => 2147483647]));
        self::assertSame(201, $this->call('POST', $path, $admin, $input));
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([2, 'contract.expiry', 3], [$response['contractTypeId'], $response['event'], $response['days']]);
        self::assertSame(422, $this->call('POST', $path, $admin, $input));
        $itemPath = $path.'/'.$response['id'];
        self::assertSame(200, $this->call('GET', $itemPath, $director));
        self::assertSame(403, $this->call('PUT', $itemPath, $director, $input));
        self::assertSame(200, $this->call('PUT', $itemPath, $admin, [...$input, 'days' => 0]));
    }

    public function testInvalidSettingsAreRejectedAndZeroDaysIsAllowed(): void
    {
        $user = $this->user(['ROLE_ADMIN']);
        $base = ['name' => 'Settings', 'days' => 0, 'roles' => ['ROLE_LAWYER'], 'isActive' => true];
        $statuses = [$this->call('PUT', '/api/notification-types/1', $user, $base)];
        foreach ([['days' => -1], ['roles' => ['ROLE_UNKNOWN']], ['roles' => [123]], ['name' => ' '], ['contractTypeId' => 1]] as $changes) { $statuses[] = $this->call('PUT', '/api/notification-types/1', $user, array_replace($base, $changes)); }
        self::assertSame([200, 422, 422, 422, 422, 422], $statuses);
    }

    public function testRepeatIntervalMustBePositiveButLeadTimeCanBeZero(): void
    {
        $user = $this->user(['ROLE_ADMIN']);
        $input = ['name' => 'Repeat', 'days' => 0, 'roles' => ['ROLE_LAWYER', 'ROLE_DIRECTOR'], 'isActive' => true];
        $invalid = $this->call('PUT', '/api/notification-types/5', $user, $input);
        $saved = $this->call('PUT', '/api/notification-types/5', $user, [...$input, 'days' => 7]);
        $body = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $lead = $this->call('PUT', '/api/notification-types/3', $user, $input);

        self::assertSame([422, 200, 'repeat', 7, 200], [$invalid, $saved, $body['timing'], $body['days'], $lead]);
    }

    public function testConfigurationIsReadAgainAndMeterGeneratorUsesChangedRolesDaysAndSwitch(): void
    {
        $director = $this->user(['ROLE_DIRECTOR', 'ROLE_ACCOUNTANT']);
        $this->user(['ROLE_TECHNICIAN']);
        $owner = new LandLord('Owner');
        $object = new RentalObject($owner, '100', 'Object', 'Address');
        $unity = new Unity('Water', true);
        $meter = new Meter($unity, new \DateTimeImmutable('2020-01-01'), 0, new \DateTimeImmutable('2027-01-01'));
        foreach ([$owner, $object, $unity, $meter, new ObjectMeter($object, $meter)] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $db = $this->em->getConnection();
        $db->executeStatement('UPDATE notification_types SET days = 2, roles = ? WHERE id = 3', ['["ROLE_DIRECTOR","ROLE_ACCOUNTANT"]']);
        $generator = static::getContainer()->get(MeterNotificationService::class);
        $early = $generator->generate(new \DateTimeImmutable('2026-11-22'));
        $db->executeStatement('UPDATE notification_types SET days = 3 WHERE id = 3');
        $due = $generator->generate(new \DateTimeImmutable('2026-11-22'));
        $again = $generator->generate(new \DateTimeImmutable('2026-11-22'));
        $db->executeStatement('UPDATE notification_types SET is_active = false WHERE id = 3');
        $this->user(['ROLE_DIRECTOR']);
        $disabled = $generator->generate(new \DateTimeImmutable('2026-11-22'));
        self::assertSame([0, 1, 0, 0, [$director->getId()]], [$early, $due, $again, $disabled, array_map('intval', $db->fetchFirstColumn('SELECT user_id FROM notifications'))]);
    }

    public function testDashboardAccessAndCleanRoutesDoNotMaskMissingApi(): void
    {
        $statuses = [];
        foreach ([['ROLE_ADMIN'], ['ROLE_DIRECTOR'], ['ROLE_LAWYER'], ['ROLE_TECHNICIAN']] as $roles) { $statuses[] = $this->call('GET', '/api/dashboard/legal/contracts', $this->user($roles)); }
        $statuses[] = $this->call('GET', '/contracts/1', null);
        $assetsFromRoot = str_contains($this->client->getResponse()->getContent(), 'src="/assets/');
        $statuses[] = $this->call('GET', '/api/not-a-route', $this->user(['ROLE_ADMIN']));
        self::assertSame([[200, 200, 200, 403, 200, 404], true], [$statuses, $assetsFromRoot]);
    }

    private function supplierData(): array
    {
        $owner = new LandLord('Owner');
        $object = new RentalObject($owner, '100', 'Supplier object', 'Address');
        $provider = new \App\Entity\Contractor('Supplier');
        $water = new Unity('Water', true);
        $power = new Unity('Power', true);
        foreach ([$owner, $object, $provider, $water, $power] as $entity) { $this->em->persist($entity); }
        $this->em->flush();

        return ['objectId' => $object->getId(), 'unityProviderId' => $provider->getId(), 'expiryDate' => '2027-03-31', 'unityIds' => [$water->getId()]];
    }

    public function testSupplierContractsKeepPreviousRecordsAndSupportOneUtilityAndSuspension(): void
    {
        $body = $this->supplierData();
        $lawyer = $this->user(['ROLE_LAWYER']);
        $created = $this->call('POST', '/api/unity-provider-contracts', $lawyer, $body);
        $first = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $updated = $this->call('PUT', '/api/unity-provider-contracts/'.$first['id'], $lawyer, [...$body, 'isSuspended' => true]);
        $state = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $second = $this->call('POST', '/api/unity-provider-contracts', $lawyer, [...$body, 'expiryDate' => '2028-03-31']);
        $this->call('GET', '/api/objects/'.$body['objectId'].'/unity-provider-contracts', $lawyer);
        $list = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $history = $this->em->getConnection()->fetchOne('SELECT is_suspended FROM unity_provider_contracts_history WHERE id = ?', [$first['id']]);

        self::assertSame([201, 200, 201, 2, 1, 'suspended', false], [$created, $updated, $second, $list['total'], count($state['unities']), $state['status'], $history]);
    }

    public function testOpenEndedSupplierContractCanAcquireAndClearAnExpiryDate(): void
    {
        $lawyer = $this->user(['ROLE_LAWYER']);
        $body = [...$this->supplierData(), 'expiryDate' => null];
        $base = '/api/unity-provider-contracts';
        self::assertSame(201, $this->call('POST', $base, $lawyer, $body));
        $record = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $path = $base.'/'.$record['id'];
        self::assertNull($record['expiryDate']);
        self::assertSame('active', $record['status']);
        foreach (['2000-01-01', null] as $expiry) {
            self::assertSame(200, $this->call('PUT', $path, $lawyer, [...$body, 'expiryDate' => $expiry]));
            self::assertSame(200, $this->call('GET', $path, $lawyer));
            $saved = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($expiry, $saved['expiryDate']);
            self::assertSame(null === $expiry ? 'active' : 'finished', $saved['status']);
        }
    }

    public function testSupplierContractsAreFilteredByBothObjectAndProvider(): void
    {
        $first = $this->supplierData();
        $other = $this->supplierData();
        $lawyer = $this->user(['ROLE_LAWYER']);
        $this->call('POST', '/api/unity-provider-contracts', $lawyer, $first);
        $created = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/unity-provider-contracts', $lawyer, [...$first, 'unityProviderId' => $other['unityProviderId']]);
        $this->call('POST', '/api/unity-provider-contracts', $lawyer, [...$first, 'objectId' => $other['objectId']]);
        $this->call('GET', '/api/objects/'.$first['objectId'].'/unity-provider-contracts?unityProviderId='.$first['unityProviderId'], $lawyer);
        $list = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $invalid = $this->call('GET', '/api/objects/'.$first['objectId'].'/unity-provider-contracts?unityProviderId=-1', $lawyer);

        self::assertSame([1, [$created['id']], 422], [$list['total'], array_column($list['items'], 'id'), $invalid]);
    }

    public function testSupplierContractValidationAndWritePermissions(): void
    {
        $body = $this->supplierData();
        $statuses = [];
        foreach ([['ROLE_DIRECTOR'], ['ROLE_TECHNICIAN']] as $roles) { $statuses[] = $this->call('POST', '/api/unity-provider-contracts', $this->user($roles), $body); }
        $lawyer = $this->user(['ROLE_LAWYER']);
        foreach ([['expiryDate' => ''], ['contractDate' => '2028-01-01'], ['unityIds' => [2147483647]]] as $change) { $statuses[] = $this->call('POST', '/api/unity-provider-contracts', $lawyer, array_replace($body, $change)); }
        self::assertSame([403, 403, 422, 422, 422], $statuses);
    }

    public function testSupplierContractExpiryUsesConfiguredDaysAndDoesNotDuplicateSuspendedContracts(): void
    {
        $body = $this->supplierData();
        $lawyer = $this->user(['ROLE_LAWYER']);
        $this->call('POST', '/api/unity-provider-contracts', $lawyer, [...$body, 'isSuspended' => true]);
        $generator = static::getContainer()->get(\App\Service\UnityProviderContractNotificationService::class);
        $early = $generator->generate(new \DateTimeImmutable('2027-02-28'));
        $due = $generator->generate(new \DateTimeImmutable('2027-03-01'));
        $again = $generator->generate(new \DateTimeImmutable('2027-03-01'));
        $this->em->getConnection()->executeStatement('UPDATE notification_types SET is_active = false WHERE id = 4');
        $this->user(['ROLE_LAWYER']);
        $off = $generator->generate(new \DateTimeImmutable('2027-03-01'));
        $rows = $this->em->getConnection()->fetchAllAssociative("SELECT kind, due_date FROM notifications WHERE kind = 'supplier_contract.expiry'");
        self::assertSame([0, 1, 0, 0, [['kind' => 'supplier_contract.expiry', 'due_date' => '2027-03-31']]], [$early, $due, $again, $off, $rows]);
    }

    public function testObjectUtilityExpiryAttentionFollowsSupplierWarningSettings(): void
    {
        $body = $this->supplierData();
        $lawyer = $this->user(['ROLE_LAWYER']);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow'));
        $expiryDate = $today->modify('+5 days')->format('Y-m-d');
        self::assertSame(201, $this->call('POST', '/api/unity-provider-contracts', $lawyer, [
            ...$body,
            'expiryDate' => $expiryDate,
            'isSuspended' => true,
        ]));
        $path = '/api/objects/'.$body['objectId'].'/unity-providers/table';

        foreach ([[4, true, false], [5, true, true], [5, false, false]] as [$days, $enabled, $expected]) {
            $this->em->getConnection()->executeStatement(
                'UPDATE notification_types SET days = ?, is_active = ? WHERE id = 4',
                [$days, (int) $enabled],
            );
            self::assertSame(200, $this->call('GET', $path, $lawyer));
            $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([$expected], array_column($response['items'], 'expiryAttention'));
        }
    }

    public function testOnlyAdminCanShowAndRestoreDeletedContractsInTheObjectUtilityTable(): void
    {
        $body = $this->supplierData();
        $lawyer = $this->user(['ROLE_LAWYER']);
        $admin = $this->user(['ROLE_ADMIN']);
        self::assertSame(201, $this->call('POST', '/api/unity-provider-contracts', $lawyer, $body));
        $contract = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $contractPath = '/api/unity-provider-contracts/'.$contract['id'];
        $unity = $this->em->find(Unity::class, $body['unityIds'][0]);
        $meters = [];
        for ($index = 0; $index < 2; ++$index) {
            $meter = new Meter($unity, new \DateTimeImmutable('2020-01-01'), 0, new \DateTimeImmutable('2027-01-01'));
            $this->em->persist($meter);
            $meters[] = $meter;
        }
        $this->em->flush();
        foreach ($meters as $meter) {
            self::assertSame(200, $this->call('POST', $contractPath.'/meters', $admin, ['meterId' => $meter->getId()]));
        }
        $installed = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $installed['meters']);

        self::assertSame(204, $this->call('DELETE', $contractPath, $lawyer));
        foreach ($meters as $meter) {
            self::assertSame(200, $this->call('GET', '/api/meters/'.$meter->getId(), $admin));
            $saved = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertNull($saved['installation']);
        }
        $path = '/api/objects/'.$body['objectId'].'/unity-providers/table';

        self::assertSame(200, $this->call('GET', $path, $admin));
        $working = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $working['items']);

        self::assertSame(403, $this->call('GET', $path.'?showDeleted=1', $lawyer));
        self::assertSame(200, $this->call('GET', $path.'?showDeleted=1', $admin));
        $withDeleted = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $withDeleted['items']);
        $contracts = array_column(array_filter(array_column($withDeleted['items'], 'contract')), null, 'id');
        self::assertTrue($contracts[$contract['id']]['isDeleted']);

        self::assertSame(204, $this->call('POST', $contractPath.'/restore', $admin));
        self::assertSame(200, $this->call('GET', $path, $admin));
        $working = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $contracts = array_column(array_filter(array_column($working['items'], 'contract')), null, 'id');
        self::assertArrayHasKey($contract['id'], $contracts);
        self::assertArrayNotHasKey('isDeleted', $contracts[$contract['id']]);
        self::assertSame([], $contracts[$contract['id']]['meters']);
        self::assertNull($contracts[$contract['id']]['meterId']);
    }

    public function testSupplierMeterSelectionIsExplicitAndRemovalPreservesHistory(): void
    {
        $body = $this->supplierData();
        $meter = new Meter($this->em->find(Unity::class, $body['unityIds'][0]), new \DateTimeImmutable('2020-01-01'), 0, new \DateTimeImmutable('2027-01-01'));
        $this->em->persist($meter);
        $this->em->flush();
        $admin = $this->user(['ROLE_ADMIN']);
        self::assertSame(201, $this->call('POST', '/api/unity-provider-contracts', $admin, [
            ...$body, 'meterId' => $meter->getId(), 'nextVerificationDate' => '2099-01-01',
        ]));
        $first = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('2027-01-01', $first['meters'][0]['nextVerificationDate']);
        $this->call('PUT', '/api/unity-provider-contracts/'.$first['id'], $admin, [...$body, 'meterId' => null]);
        $second = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $oldMeter = $this->em->getConnection()->fetchOne('SELECT meter_id FROM unity_provider_contracts_history WHERE id = ? ORDER BY valid_to ASC LIMIT 1', [$first['id']]);
        $free = $this->call('GET', '/api/meters?state=uninstalled', $admin);
        $list = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([$meter->getId(), [$meter->getId()], null, [], $meter->getId(), [$meter->getId()], 200], [$first['meterId'], array_column($first['meters'], 'id'), $second['meterId'], $second['meters'], $oldMeter, array_column($list['items'], 'id'), $free]);
    }

    public function testSupplierContractCanManageMultipleMetersIndependentlyOfItsDetails(): void
    {
        $body = $this->supplierData();
        $unity = $this->em->find(Unity::class, $body['unityIds'][0]);
        $first = new Meter($unity, new \DateTimeImmutable('2020-01-01'), 0, new \DateTimeImmutable('2027-01-01'));
        $second = new Meter($unity, new \DateTimeImmutable('2020-01-01'), 0, new \DateTimeImmutable('2027-01-01'));
        $this->em->persist($first);
        $this->em->persist($second);
        $this->em->flush();

        $admin = $this->user(['ROLE_ADMIN']);
        $lawyer = $this->user(['ROLE_LAWYER']);
        $technician = $this->user(['ROLE_TECHNICIAN']);
        $director = $this->user(['ROLE_DIRECTOR']);
        self::assertSame(201, $this->call('POST', '/api/unity-provider-contracts', $admin, $body));
        $created = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $contract = '/api/unity-provider-contracts/'.$created['id'];
        self::assertSame(200, $this->call('POST', $contract.'/meters', $admin, ['meterId' => $first->getId()]));
        self::assertSame(200, $this->call('POST', $contract.'/meters', $technician, [
            'meterId' => $second->getId(), 'nextVerificationDate' => '2099-01-01',
        ]));
        $attached = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['2027-01-01', '2027-01-01'], array_column($attached['meters'], 'nextVerificationDate'));
        self::assertSame(200, $this->call('PUT', $contract, $lawyer, [...$body, 'contractNum' => 'Updated']));
        $updated = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$first->getId(), $second->getId()], array_column($updated['meters'], 'id'));

        self::assertSame(403, $this->call('DELETE', $contract.'/meters/'.$first->getId(), $lawyer));
        self::assertSame(200, $this->call('DELETE', $contract.'/meters/'.$first->getId(), $director));
        $remaining = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$second->getId()], array_column($remaining['meters'], 'id'));
        self::assertSame(200, $this->call('DELETE', $contract.'/meters/'.$second->getId(), $technician));
        $detached = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $detached['meters']);
    }

    public function testOccupiedMeterCannotBeSelectedForAnotherContract(): void
    {
        $body = $this->supplierData();
        $meter = new Meter($this->em->find(Unity::class, $body['unityIds'][0]), new \DateTimeImmutable('2020-01-01'), 0, new \DateTimeImmutable('2027-01-01'));
        $this->em->persist($meter);
        $this->em->flush();
        $admin = $this->user(['ROLE_ADMIN']);
        $this->call('POST', '/api/unity-provider-contracts', $admin, [...$body, 'meterId' => $meter->getId()]);
        $first = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $rejected = $this->call('POST', '/api/unity-provider-contracts', $admin, [...$body, 'meterId' => $meter->getId()]);
        // The rejected transaction closes Doctrine's manager. This browser keeps the kernel between requests.
        $this->em = static::getContainer()->get('doctrine')->resetManager();
        $this->call('PUT', '/api/meters/'.$meter->getId().'/installation', $admin, []);
        $this->call('GET', '/api/unity-provider-contracts/'.$first['id'], $admin);
        $detached = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([422, null, []], [$rejected, $detached['meterId'], $detached['meters']]);
    }

    public function testSupplierDashboardFiltersCombineBeforePagination(): void
    {
        $body = $this->supplierData();
        $lawyer = $this->user(['ROLE_LAWYER']);
        $object = $this->em->find(RentalObject::class, $body['objectId']);
        $provider = $this->em->find(\App\Entity\Contractor::class, $body['unityProviderId']);
        $water = $this->em->find(Unity::class, $body['unityIds'][0]);
        $link = new \App\Entity\ObjectUnityProvider($provider, $object, $water);
        $meter = new Meter($water, new \DateTimeImmutable('2020-01-01'), 0, new \DateTimeImmutable('2027-01-01'));
        foreach ([$link, $meter] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $admin = $this->user(['ROLE_ADMIN']);
        $this->call('POST', '/api/unity-provider-contracts', $admin, [...$body, 'meterId' => $meter->getId(), 'expiryDate' => '2099-01-01']);
        $created = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/unity-provider-contracts', $lawyer, [...$body, 'isSuspended' => true, 'expiryDate' => '2099-01-01']);
        $this->call('POST', '/api/unity-provider-contracts', $lawyer, [...$body, 'unityIds' => [$this->em->getRepository(Unity::class)->findOneBy(['name' => 'Power'])->getId()], 'expiryDate' => '2099-01-01']);
        $this->call('POST', '/api/unity-provider-contracts', $lawyer, [...$body, 'expiryDate' => '2000-01-01']);
        $base = '/api/unity-provider-contracts?unityProviderId='.$body['unityProviderId'];
        $this->call('GET', $base.'&status=active&unityId='.$water->getId().'&withMeters=1', $lawyer);
        $matching = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->call('GET', $base.'&status=active&unityId='.$this->em->getRepository(Unity::class)->findOneBy(['name' => 'Power'])->getId().'&withMeters=1', $lawyer);
        $withoutMeter = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->call('GET', $base.'&status=finished', $lawyer);
        $finished = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $invalid = $this->call('GET', $base.'&status=unknown', $lawyer);

        self::assertSame([1, [$created['id']], 0, 1, 422], [$matching['total'], array_column($matching['items'], 'id'), $withoutMeter['total'], $finished['total'], $invalid]);
    }
}
