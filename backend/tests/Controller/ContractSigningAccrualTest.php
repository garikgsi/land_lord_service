<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\ContractPaymentInput;
use App\Entity\AccessToken;
use App\Entity\LandLord;
use App\Entity\Ownership;
use App\Entity\RentalObject;
use App\Entity\Renter;
use App\Entity\User;
use App\Event\ContractHistoryAction;
use App\Event\ContractHistoryEvent;
use App\Service\ContractPaymentService;
use App\Service\ServiceSettingsService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ContractSigningAccrualTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $token;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clock = new MockClock('2027-02-10 12:00:00 +03:00');
        static::getContainer()->set('clock', $this->clock);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        if (!str_ends_with($this->em->getConnection()->getDatabase(), '_test')) {
            throw new \LogicException('Separate test database required.');
        }
        $this->em->getConnection()->beginTransaction();
        $this->token = $this->token('ROLE_LAWYER');
    }

    private function token(string $role, ?string $firstName = null, ?string $lastName = null): string
    {
        $user = new User(bin2hex(random_bytes(8)).'@signing-accrual.test');
        $user->setRoles([$role]);
        $user->setActive(true);
        $user->setFirstName($firstName);
        $user->setLastName($lastName);
        $token = bin2hex(random_bytes(32));
        $this->em->persist($user);
        $this->em->persist(new AccessToken($user, $token, new \DateTimeImmutable('+1 hour')));
        $this->em->flush();

        return $token;
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    private function body(): array
    {
        $owner = new LandLord('Accrual owner');
        $object = new RentalObject($owner, '100', 'Accrual object', 'Address');
        $renter = new Renter($this->em->find(Ownership::class, 1), 'Accrual renter');
        foreach ([$owner, $object, $renter] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return ['objectId' => $object->getId(), 'renterId' => $renter->getId(), 'contractTypeId' => 1, 'contractNum' => 'ACCRUAL-1', 'contractDate' => '2026-12-01', 'expiryDate' => '2027-04-30', 'monthlyPayment' => '10000', 'securityPayment' => '0', 'square' => '40', 'isSigned' => false, 'utilityPayment' => 'independent'];
    }

    private function call(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token)], content: null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));

        $response = $this->client->getResponse();

        return 204 === $response->getStatusCode() ? [] : json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testSecurityDepositIsChargedOnSigningAndCanBePartlyCredited(): void
    {
        if (!static::getContainer()->get(ContractPaymentService::class)->isDepositAvailable()) {
            self::markTestSkipped('Apply Version20261202150000 to the test database first.');
        }

        $this->clock->modify('2027-02-02 12:00:00 +03:00');
        $body = [...$this->body(), 'contractDate' => '2027-02-01', 'monthlyPayment' => '30000', 'securityPayment' => '50000'];
        $draft = $this->call('POST', '/api/contracts', $body);
        self::assertResponseStatusCodeSame(201);
        self::assertNull($draft['securityBalance']);
        $summaryPath = '/api/accruals/debt-summary?objectId='.$body['objectId'];
        self::assertEquals(0, $this->call('GET', $summaryPath, token: $this->token('ROLE_DIRECTOR'))['depositDue']);
        $path = '/api/contracts/'.$draft['id'];
        self::assertSame([], $this->call('GET', $path.'/accruals')['items']);
        $sign = [...$body, 'isSigned' => true];
        $preview = $this->call('POST', $path.'/signing-preview', $sign);
        $signed = $this->call('PUT', $path, [...$sign, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseIsSuccessful();
        self::assertSame('50000', $signed['securityBalance']['debt']);

        $director = $this->token('ROLE_DIRECTOR');
        $read = fn (): array => $this->call('GET', $path.'/accruals', token: $director);
        $items = array_column($read()['items'], null, 'isSecurityDeposit');
        self::assertSame('rent', $items[0]['accrualType']);
        self::assertSame('securityDeposit', $items[1]['accrualType']);
        $cardDeposits = $this->call('GET', $path.'/accruals?accrualType=securityDeposit');
        self::assertSame([$items[1]['id']], array_column($cardDeposits['items'], 'id'));
        $cardNextMonth = $this->call('GET', $path.'/accruals?accrualType=securityDeposit&periodMonth=2027-03-01');
        self::assertSame(0, $cardNextMonth['total']);
        self::assertSame(['2027-02-01'], $cardNextMonth['accruedPeriods']);
        self::assertSame($cardDeposits['securityBalance'], $cardNextMonth['securityBalance']);
        $deposit = $path.'/accruals/'.$items[1]['id'];
        $rent = $path.'/accruals/'.$items[0]['id'];
        $scope = '&objectId='.$body['objectId'];
        $depositFilter = $this->call('GET', '/api/accruals?allPeriods=1&accrualType=securityDeposit'.$scope);
        self::assertSame([$items[1]['id']], array_column($depositFilter['items'], 'id'));
        $immediateDebt = $this->call('GET', '/api/accruals?debtOnly=1'.$scope)['items'];
        self::assertSame([true], array_column($immediateDebt, 'isSecurityDeposit'));
        $futurePath = '/api/accruals?periodMonth=2027-03-01'.$scope;
        self::assertSame([true], array_column($this->call('GET', $futurePath)['items'], 'isSecurityDeposit'));

        $beforeReceipts = $this->clock->now();
        $this->clock->sleep(1);
        $this->call('POST', $deposit.'/payments', ['amount' => '20000', 'paymentDate' => '2027-02-02'], $director);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('30000', $read()['securityBalance']['debt']);
        $this->clock->sleep(1);
        $credited = $this->call('POST', $rent.'/deposit-credit', token: $director);
        $creditedAt = $this->clock->now();
        self::assertResponseStatusCodeSame(201);
        self::assertSame('20000', $credited['amount']);
        $current = $read();
        $rentState = array_column($current['items'], null, 'isSecurityDeposit')[0];
        self::assertTrue($rentState['payments'][0]['isDepositCredit']);
        self::assertFalse($rentState['canCorrect']);
        $this->call('POST', $rent.'/corrections', ['type' => 'discount', 'amount' => '29000', 'expectedAmount' => '30000'], $director);
        self::assertResponseStatusCodeSame(409);
        self::assertEquals(10000, $rentState['remainingAmount']);
        self::assertEquals(0, $current['securityBalance']['available']);

        $summary = $this->call('GET', '/api/accruals/debt-summary?unpaidOnly=1'.$scope, token: $director);
        self::assertResponseIsSuccessful();
        self::assertEquals(0, $summary['rentDue']);
        self::assertEquals(30000, $summary['depositDue']);
        self::assertEquals(80000, $summary['charged']);
        self::assertEquals(40000, $summary['paid']);
        self::assertEquals(20000, array_sum(array_column($summary['days'], 'amount')));
        self::assertEquals(20000, $summary['received']);
        self::assertSame('2027-02-01', $summary['days'][0]['date']);
        self::assertNull($summary['receivedChangePercent']);
        self::assertSame([$body['objectId']], array_column($summary['objectDebts'], 'id'));
        self::assertEquals(30000, $summary['objectDebts'][0]['amount']);

        $historical = static::getContainer()->get(ContractPaymentService::class)->securityBalanceAt($draft['id'], $beforeReceipts);
        self::assertSame('50000', $historical['debt']);
        self::assertEquals(0, $historical['available']);

        $depositState = array_column($current['items'], null, 'isSecurityDeposit')[1];
        $ascending = $this->call('GET', $path.'/accruals?sort=remainingAmount', token: $director);
        $descending = $this->call('GET', $path.'/accruals?sort=-remainingAmount', token: $director);
        self::assertSame([$rentState['id'], $depositState['id']], array_column($ascending['items'], 'id'));
        self::assertSame([$depositState['id'], $rentState['id']], array_column($descending['items'], 'id'));
        $registry = $this->call('GET', '/api/accruals?allPeriods=1&sort=remainingAmount'.$scope, token: $director);
        self::assertSame(array_column($ascending['items'], 'id'), array_column($registry['items'], 'id'));
        self::assertSame(array_column($ascending['items'], 'remainingAmount'), array_column($registry['items'], 'remainingAmount'));
        $this->call('DELETE', $deposit.'/payments/'.$depositState['payments'][0]['id'], token: $director);
        self::assertResponseStatusCodeSame(409);
        $this->clock->sleep(1);
        $this->call('DELETE', $rent.'/payments/'.$rentState['payments'][0]['id'], token: $director);
        self::assertResponseStatusCodeSame(204);
        $restored = $read();
        self::assertSame('20000', $restored['securityBalance']['available']);
        self::assertEquals(30000, array_column($restored['items'], null, 'isSecurityDeposit')[0]['remainingAmount']);
        $beforeCancellation = static::getContainer()->get(ContractPaymentService::class)->securityBalanceAt($draft['id'], $creditedAt);
        self::assertEquals(0, $beforeCancellation['available']);
        $this->call('POST', $deposit.'/payments', ['full' => true], $director);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([], $this->call('GET', $futurePath)['items']);
    }

    public function testDashboardReportsReadTheCurrentTypeNameFromTheCatalogue(): void
    {
        $this->clock->modify('2027-02-10 12:00:00 +03:00');
        $body = $this->body();
        $connection = $this->em->getConnection();
        $typeId = $connection->fetchOne("INSERT INTO contract_types (name) VALUES ('Initial type') RETURNING id");
        $spaceId = $connection->fetchOne(
            "INSERT INTO spaces (object_id, name, square) VALUES (?, 'Report space', 40) RETURNING id",
            [$body['objectId']],
        );
        $contractId = $connection->fetchOne(
            <<<'SQL'
                INSERT INTO contracts (space_id, renter_id, land_lord_id, contract_type_id, security_payment,
                                       contract_date, expiry_date, contract_num, monthly_payment, is_signed, utility_payment)
                SELECT ?, ?, land_lord_id, ?, 0, '2027-02-01', '2027-04-30', 'Report contract', 1000, true, 'independent'
                FROM objects WHERE id = ? RETURNING id
                SQL,
            [$spaceId, $body['renterId'], $typeId, $body['objectId']],
        );
        $connection->executeStatement(
            "INSERT INTO contract_accruals (contract_id, period_month, period_start, period_end, monthly_payment, amount)
             VALUES (?, '2027-02-01', '2027-02-01', '2027-02-28', 1000, 1000)",
            [$contractId],
        );
        $connection->update('contract_types', ['name' => 'Renamed type'], ['id' => $typeId]);
        $filter = '?objectId='.$body['objectId'];
        $accountant = $this->token('ROLE_ACCOUNTANT');

        $debts = $this->call('GET', '/api/accruals'.$filter.'&unpaidOnly=1', token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame(['Renamed type'], array_column($debts['items'], 'contractTypeName'));
        $accruals = $this->call('GET', '/api/accruals/report'.$filter, token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame(['Renamed type'], array_column($accruals['items'], 'contractTypeName'));
        $contracts = $this->call('GET', '/api/contracts/interventions'.$filter);
        self::assertResponseIsSuccessful();
        self::assertSame(['rental'], array_column($contracts['items'], 'contractType'));
        self::assertSame(['Renamed type'], array_column($contracts['items'], 'contractTypeLabel'));
    }

    public function testAccrualReportIncludesActiveContractsEvenWithoutCurrentAccruals(): void
    {
        $fixtures = [];
        $create = function (string $name, array $overrides) use (&$fixtures): int {
            $body = [...$this->body(), 'contractNum' => '!Report '.$name, ...$overrides];
            $result = $this->call('POST', '/api/contracts', $body);
            self::assertResponseStatusCodeSame(201);
            $fixtures[$result['id']] = $body;

            return $result['id'];
        };
        $connection = $this->em->getConnection();
        $variable = $create('variable', [
            'contractDate' => '2027-02-01',
            'utilityPayment' => 'variable',
            'securityPayment' => '3000',
        ]);
        $independent = $create('independent', []);
        $draft = $create('draft', []);
        $annulled = $create('annulled', []);
        $connection->executeStatement(
            'UPDATE contracts SET is_signed = true WHERE id IN (?, ?, ?)',
            [$variable, $independent, $annulled],
        );
        $connection->update('contracts', ['annulment_date' => '2027-02-09'], ['id' => $annulled]);

        $accountant = $this->token('ROLE_ACCOUNTANT');
        $director = $this->token('ROLE_DIRECTOR');
        $report = '/api/accruals/report?sort=contractNum';
        $this->call('GET', $report);
        self::assertResponseStatusCodeSame(403);
        $byContract = function (string $token, string $filters = '') use ($report): array {
            $result = $this->call('GET', $report.$filters, token: $token);
            self::assertResponseIsSuccessful();

            return array_column($result['items'], null, 'id');
        };

        $rows = $byContract($accountant);
        self::assertArrayNotHasKey($draft, $rows);
        self::assertArrayNotHasKey($annulled, $rows);
        self::assertSame('2027-02-01', $rows[$variable]['periodMonth']);
        self::assertSame('Accrual object', $rows[$variable]['objectName']);
        self::assertNull($rows[$variable]['rent']);
        self::assertFalse($rows[$variable]['rentBelowMonthlyPayment']);
        self::assertNull($rows[$variable]['utility']);
        self::assertTrue($rows[$variable]['utilityRequired']);
        self::assertFalse($rows[$independent]['utilityRequired']);
        self::assertTrue($rows[$variable]['canAddAccrual']);

        $object = '&objectId='.$fixtures[$variable]['objectId'];
        $renter = '&renterId='.$fixtures[$variable]['renterId'];
        $missing = $byContract($accountant, $object.$renter.'&noAccruals=1');
        self::assertSame([$variable], array_keys($missing));
        self::assertSame([], $byContract($accountant, $object.'&renterId='.$fixtures[$independent]['renterId']));
        self::assertArrayNotHasKey($independent, $byContract($accountant, '&accrualType=utility'));
        self::assertSame([], $byContract($accountant, $object.'&periodMonth=2027-05-01'));
        $march = $byContract($accountant, $object.'&periodMonth=2027-03-01&noAccruals=1');
        self::assertSame('2027-03-01', $march[$variable]['periodMonth']);
        self::assertTrue($march[$variable]['canAddAccrual']);

        foreach ([$variable, $independent] as $id) {
            $this->call('POST', '/api/contracts/'.$id.'/accruals', ['periodMonth' => '2027-02-01'], $accountant);
            self::assertResponseStatusCodeSame(201);
        }

        $connection->update('contracts', ['monthly_payment' => '11000'], ['id' => $variable]);
        $rows = $byContract($accountant);
        self::assertSame('10000.00', $rows[$variable]['rent']['amount']);
        self::assertFalse($rows[$variable]['rentBelowMonthlyPayment']);
        self::assertFalse($rows[$variable]['canAddAccrual']);
        self::assertFalse($rows[$variable]['rent']['canCorrect']);
        self::assertSame('unpaid', $rows[$variable]['utility']['utility']['status']);
        self::assertFalse($rows[$variable]['utility']['utility']['canCancel']);
        self::assertNull($rows[$independent]['utility']);
        self::assertSame([], $byContract($accountant, $object.'&noAccruals=1'));
        self::assertSame([], $byContract($accountant, $object.'&accrualType=utility&noAccruals=1'));

        $connection->update('contracts', ['utility_payment' => 'variable'], ['id' => $independent]);
        $independentObject = '&objectId='.$fixtures[$independent]['objectId'];
        self::assertFalse($byContract($accountant, $independentObject)[$independent]['utilityRequired']);
        self::assertTrue($byContract($accountant, $independentObject.'&periodMonth=2027-03-01')[$independent]['utilityRequired']);

        $connection->update('contracts', ['monthly_payment' => '10000'], ['id' => $variable]);
        $rent = '/api/contracts/'.$variable.'/accruals/'.$rows[$variable]['rent']['id'];
        $utility = '/api/contracts/'.$variable.'/accruals/'.$rows[$variable]['utility']['id'];
        $this->call('POST', $rent.'/corrections', ['type' => 'discount', 'amount' => '9000', 'expectedAmount' => '10000.00'], $director);
        self::assertResponseStatusCodeSame(204);
        $this->call('PUT', $utility.'/utility/cancelled', token: $director);
        self::assertResponseStatusCodeSame(204);
        $updated = $byContract($director)[$variable];
        self::assertSame('9000', $updated['rent']['amount']);
        self::assertTrue($updated['rentBelowMonthlyPayment']);
        self::assertTrue($updated['rent']['canCorrect']);
        self::assertSame('10000.00', $updated['rent']['fullAccrual']['amount']);
        self::assertSame('cancelled', $updated['utility']['utility']['status']);
        self::assertSame([$variable], array_keys($byContract($director, $object.'&accrualType=utility&noAccruals=1')));
        self::assertSame([], $byContract($director, $object.'&accrualType=rent&noAccruals=1'));
        self::assertSame([], $byContract($director, $object.'&noAccruals=1'));

        $this->call('GET', $report.'&periodMonth=2027-02-15', token: $director);
        self::assertResponseStatusCodeSame(422);
        $this->call('GET', $report.'&accrualType=securityDeposit', token: $director);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAccrualReportUsesProratedRentForTheFirstMonthWithoutDiscount(): void
    {
        $body = $this->body();
        $connection = $this->em->getConnection();
        $spaceId = $connection->fetchOne(
            "INSERT INTO spaces (object_id, name, square) VALUES (?, 'Accrual space', 40) RETURNING id",
            [$body['objectId']],
        );
        $contractId = $connection->fetchOne(
            <<<'SQL'
                INSERT INTO contracts (space_id, renter_id, land_lord_id, contract_type_id, security_payment,
                                       contract_date, expiry_date, contract_num, monthly_payment, is_signed, utility_payment)
                SELECT ?, ?, land_lord_id, 1, 0, '2027-02-10', '2027-04-30', 'Prorated rent', 1000, true, 'independent'
                FROM objects WHERE id = ?
                RETURNING id
                SQL,
            [$spaceId, $body['renterId'], $body['objectId']],
        );
        $accountant = $this->token('ROLE_ACCOUNTANT');
        $objectFilter = '?objectId='.$body['objectId'];
        $reportPath = '/api/accruals/report'.$objectFilter;

        $missing = $this->call('GET', $reportPath, token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame('1000', $missing['items'][0]['contractAmount']);
        self::assertNull($missing['items'][0]['rent']);

        $accrualId = $connection->fetchOne(
            <<<'SQL'
                INSERT INTO contract_accruals (contract_id, period_month, period_start, period_end, monthly_payment, amount)
                VALUES (?, '2027-02-01', '2027-02-10', '2027-02-28', 1000, 678.57)
                RETURNING id
                SQL,
            [$contractId],
        );

        $report = $this->call('GET', $reportPath, token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $report['items']);
        self::assertSame('678.57', $report['items'][0]['contractAmount']);
        self::assertSame('678.57', $report['items'][0]['rent']['amount']);
        self::assertFalse($report['items'][0]['rentBelowMonthlyPayment']);
        self::assertSame(['contractAmount' => '678.57', 'rent' => '678.57', 'difference' => '0.00'], $report['totals']);

        $summary = $this->call('GET', '/api/accruals/report/summary'.$objectFilter, token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame($report['totals'], array_intersect_key($summary, $report['totals']));

        $discounts = $this->call('GET', $reportPath.'&discountOnly=1', token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame([], $discounts['items']);

        $director = $this->token('ROLE_DIRECTOR');
        $correctionsPath = '/api/contracts/'.$contractId.'/accruals/'.$accrualId.'/corrections';
        $this->call('POST', $correctionsPath, ['type' => 'discount', 'amount' => '500', 'expectedAmount' => '678.57'], $director);
        self::assertResponseStatusCodeSame(204);
        $discounted = $this->call('GET', $reportPath.'&discountOnly=1', token: $director);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $discounted['items']);
        self::assertSame('1000', $discounted['items'][0]['contractAmount']);
        self::assertSame('500', $discounted['items'][0]['rent']['amount']);
        self::assertTrue($discounted['items'][0]['rentBelowMonthlyPayment']);

        $this->call('POST', $correctionsPath, [
            'type' => 'restore',
            'amount' => '678.57',
            'expectedAmount' => '500',
            'expectedCorrectionId' => $discounted['items'][0]['rent']['fullAccrual']['correctionId'],
        ], $director);
        self::assertResponseStatusCodeSame(204);
        $restored = $this->call('GET', $reportPath, token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame($report['totals'], $restored['totals']);
        self::assertFalse($restored['items'][0]['rentBelowMonthlyPayment']);
    }

    public function testAccrualReportTotalsIncludeEveryFilteredPage(): void
    {
        $body = [...$this->body(), 'square' => '1'];
        $connection = $this->em->getConnection();
        $ids = [];
        for ($index = 1; $index <= 21; ++$index) {
            $contract = $this->call('POST', '/api/contracts', [
                ...$body,
                'contractNum' => sprintf('Totals-%02d', $index),
                'monthlyPayment' => 21 === $index ? '200.02' : '100.01',
            ]);
            self::assertResponseStatusCodeSame(201);
            $ids[] = $contract['id'];
            $connection->update('contracts', ['is_signed' => true], ['id' => $contract['id']]);
        }

        $accountant = $this->token('ROLE_ACCOUNTANT');
        foreach ([$ids[0], $ids[20]] as $id) {
            $this->call('POST', '/api/contracts/'.$id.'/accruals', ['periodMonth' => '2027-02-01'], $accountant);
            self::assertResponseStatusCodeSame(201);
        }

        $path = '/api/accruals/report?objectId='.$body['objectId'].'&sort=contractAmount';
        $first = $this->call('GET', $path.'&page=1', token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertCount(20, $first['items']);
        self::assertSame(21, $first['total']);
        self::assertSame('100.01', $first['items'][0]['contractAmount']);
        self::assertSame(['contractAmount' => '2200.22', 'rent' => '300.03', 'difference' => '-1900.19'], $first['totals']);

        $second = $this->call('GET', $path.'&page=2', token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame([$ids[20]], array_column($second['items'], 'id'));
        self::assertSame('200.02', $second['items'][0]['contractAmount']);
        self::assertSame($first['totals'], $second['totals']);

        $missing = $this->call('GET', $path.'&noAccruals=1', token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame(19, $missing['total']);
        self::assertSame(['contractAmount' => '1900.19', 'rent' => '0', 'difference' => '-1900.19'], $missing['totals']);

        $this->call('POST', '/api/contracts/'.$ids[0].'/accruals', ['periodMonth' => '2027-01-01'], $accountant);
        self::assertResponseStatusCodeSame(201);

        $summaryPath = '/api/accruals/report/summary?objectId='.$body['objectId'].'&page=2';
        $summary = $this->call('GET', $summaryPath, token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame($first['totals'], array_intersect_key($summary, $first['totals']));
        self::assertSame([2, 19, 0, 0], [$summary['rentPosted'], $summary['rentMissing'], $summary['utilityPosted'], $summary['utilityMissing']]);
        self::assertSame('100.01', $summary['previousRent']);
        self::assertSame('200.0000', $summary['rentChangePercent']);
        self::assertSame([['id' => $body['renterId'], 'name' => 'Accrual renter', 'amount' => '300.03']], $summary['tenantAccruals']);

        $missing = $this->call('GET', $summaryPath.'&noAccruals=1', token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame([0, 19], [$missing['rentPosted'], $missing['rentMissing']]);

        $contractAccruals = '/api/contracts/'.$ids[20].'/accruals';
        $posted = $this->call('GET', $contractAccruals.'?periodMonth=2027-02-01', token: $accountant);
        $rent = array_column($posted['items'], null, 'accrualType')['rent'];
        $director = $this->token('ROLE_DIRECTOR');
        $this->call('POST', $contractAccruals.'/'.$rent['id'].'/corrections', [
            'type' => 'discount',
            'amount' => '0',
            'expectedAmount' => $rent['amount'],
        ], $director);
        self::assertResponseStatusCodeSame(204);

        $discounted = $this->call('GET', $path.'&discountOnly=1', token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $discounted['total']);
        self::assertSame([$ids[20]], array_column($discounted['items'], 'id'));
        self::assertSame(['contractAmount' => '200.02', 'rent' => '0', 'difference' => '-200.02'], $discounted['totals']);

        $summary = $this->call('GET', $summaryPath.'&discountOnly=1', token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame($discounted['totals'], array_intersect_key($summary, $discounted['totals']));
        self::assertSame([1, 0], [$summary['rentPosted'], $summary['rentMissing']]);

        $unfiltered = $this->call('GET', $path.'&discountOnly=0', token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertSame(21, $unfiltered['total']);

        $this->call('GET', $summaryPath);
        self::assertResponseStatusCodeSame(403);
        $this->call('GET', '/api/accruals/debt-summary?periodMonth=2027-02-01');
        self::assertResponseStatusCodeSame(403);
    }

    public function testUtilityDebtStartsOnCreditDueDayInMoscow(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'utilityPayment' => 'variable'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'].'/accruals';
        $scope = '?accrualType=utility&periodMonth=2027-01-01';
        $report = $scope.'&objectId='.$body['objectId'];
        $director = $this->token('ROLE_DIRECTOR');
        $accountant = $this->token('ROLE_ACCOUNTANT');
        $summary = fn () => $this->call('GET', '/api/accruals/debt-summary'.$report, token: $director);
        $debts = fn () => $this->call('GET', '/api/accruals'.$report.'&debtOnly=1', token: $director)['items'];
        $this->clock->modify('2027-02-17 23:59:59 +03:00');
        $row = $this->call('GET', $path.$scope)['items'][0];
        self::assertSame('2027-02-18', $row['paymentDueDate']);
        self::assertFalse($row['utility']['hasDebt']);
        self::assertSame(0, $summary()['utilityDebt']);
        self::assertSame(1, $summary()['utilityUnpaid']);
        self::assertSame([], $debts());
        $this->clock->modify('+1 second');
        self::assertTrue($debts()[0]['utility']['hasDebt']);
        self::assertSame(1, $summary()['utilityDebt']);
        $payment = $path.'/'.$row['id'].'/utility/';
        $this->call('PUT', $payment.'partial', token: $accountant);
        self::assertTrue($this->call('GET', $path.$scope)['items'][0]['utility']['hasDebt']);
        self::assertSame(1, $summary()['utilityDebt']);
        $this->call('PUT', $payment.'paid', token: $accountant);
        self::assertFalse($this->call('GET', $path.$scope)['items'][0]['utility']['hasDebt']);
        self::assertSame(0, $summary()['utilityDebt']);
        self::assertSame([], $debts());
    }

    public function testUtilityPaymentSettingsApplyToExistingAccruals(): void
    {
        // Exercise real storage once the owner has applied the settings migration.
        if (!$this->em->getConnection()->fetchOne("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('service_settings') AND attname = 'utility_payment_order' AND NOT attisdropped)")) {
            $row = ['utility_payment_order' => 'credit', 'utility_payment_due_day' => 18];
            $connection = $this->createStub(Connection::class);
            $connection->method('fetchOne')->willReturn(true);
            $connection->method('fetchAssociative')->willReturnCallback(static function () use (&$row): array {
                return $row;
            });
            $connection->method('update')->willReturnCallback(static function (string $table, array $fields, array $criteria) use (&$row): int {
                self::assertSame('service_settings', $table);
                self::assertSame(['id' => 1], $criteria);
                $row = $fields;

                return 1;
            });
            $em = $this->createStub(EntityManagerInterface::class);
            $em->method('getConnection')->willReturn($connection);
            static::getContainer()->set(ServiceSettingsService::class, new ServiceSettingsService($em));
        }

        $admin = $this->token('ROLE_ADMIN');
        $director = $this->token('ROLE_DIRECTOR');
        $settings = '/api/settings/utility-payment';
        $advance = ['paymentOrder' => 'advance', 'paymentDueDay' => 25];
        $this->call('PUT', $settings, $advance, $director);
        self::assertResponseStatusCodeSame(403);
        foreach ([['paymentOrder' => 'other'], ['paymentDueDay' => 0], ['paymentDueDay' => 29], ['paymentDueDay' => 30], ['paymentDueDay' => 31]] as $invalid) {
            $this->call('PUT', $settings, $invalid + $advance, $admin);
            self::assertResponseStatusCodeSame(422);
        }

        $body = [...$this->body(), 'isSigned' => true, 'utilityPayment' => 'variable'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'].'/accruals?accrualType=utility';
        $months = fn () => array_column($this->call('GET', $path)['items'], 'paymentDueDate', 'periodMonth');
        $summary = fn () => $this->call('GET', '/api/accruals/debt-summary?objectId='.$body['objectId'].'&allPeriods=1', token: $director);
        self::assertSame('2027-01-18', $months()['2026-12-01']);
        self::assertSame(1, $summary()['utilityDebt']);
        self::assertSame($advance, $this->call('PUT', $settings, $advance, $admin));
        self::assertSame($advance, $this->call('GET', $settings));
        self::assertSame('2027-01-25', $months()['2027-01-01']);
        self::assertSame(2, $summary()['utilityDebt']);
        $this->call('PUT', $settings, ['paymentOrder' => 'advance', 'paymentDueDay' => null], $admin);
        self::assertResponseIsSuccessful();
        self::assertSame(['paymentOrder' => 'advance', 'paymentDueDay' => null], $this->call('GET', $settings));
        self::assertSame('2027-01-31', $months()['2027-01-01']);
        self::assertSame('2027-02-28', $months()['2027-02-01']);
        $this->call('PUT', $settings, ['paymentOrder' => 'credit', 'paymentDueDay' => 28], $admin);
        self::assertResponseIsSuccessful();
        self::assertSame('2027-02-28', $months()['2027-01-01']);
    }

    public function testQuarterlyDebtStartsOnCreditDeadlineAndNeverCreatesUtility(): void
    {
        $this->clock->modify('2026-12-20 12:00:00 +03:00');
        $body = [...$this->body(),
            'isSigned' => true,
            'contractDate' => '2027-01-01',
            'expiryDate' => '2027-06-30',
            'monthlyPayment' => '90000',
            'paymentOrder' => 'credit',
            'paymentPeriod' => 'quarter',
            'paymentDueDay' => 5,
            'utilityPayment' => 'variable',
        ];
        $signed = $this->call('POST', '/api/contracts', $body);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('quarter', $signed['paymentPeriod']);
        self::assertSame('2027-04-05', $signed['paymentDueDate']);
        $contract = '/api/contracts/'.$signed['id'];
        self::assertSame([], $this->call('GET', $contract.'/accruals')['items']);

        $this->clock->modify('2027-01-01 12:00:00 +03:00');
        $command = new CommandTester((new Application(self::$kernel))->find('app:accruals:monthly'));
        self::assertSame(0, $command->execute([]));
        self::assertSame(0, $command->execute([]));
        $items = $this->call('GET', $contract.'/accruals')['items'];
        self::assertCount(1, $items);
        self::assertSame('rent', $items[0]['accrualType']);
        self::assertSame(3, $items[0]['billingMonths']);
        self::assertSame('2027-03-31', $items[0]['periodEnd']);
        self::assertSame('2027-04-05', $items[0]['paymentDueDate']);

        $scope = 'periodMonth=2027-02-01&objectId='.$body['objectId'];
        $registry = '/api/accruals?'.$scope;
        $this->clock->modify('2027-02-15 12:00:00 +03:00');
        $contracts = $this->call('GET', '/api/contracts?objectId='.$body['objectId']);
        self::assertResponseIsSuccessful();
        self::assertSame('2027-04-05', $contracts['items'][0]['paymentDueDate']);
        $objectContracts = $this->call('GET', '/api/objects/'.$body['objectId'].'/contracts');
        self::assertResponseIsSuccessful();
        self::assertSame('2027-04-05', $objectContracts['items'][0]['paymentDueDate']);

        $actor = $this->token('ROLE_DIRECTOR');
        $this->clock->modify('2027-04-04 23:59:59 +03:00');
        $before = $this->call('GET', $registry.'&unpaidOnly=1', token: $actor);
        self::assertCount(1, $before['items']);
        self::assertSame('2027-04-05', $before['items'][0]['paymentDueDate']);
        self::assertEquals(90000, $before['items'][0]['remainingAmount']);
        self::assertEquals(0, $before['items'][0]['debtAmount']);
        self::assertSame([], $this->call('GET', $registry.'&debtOnly=1', token: $actor)['items']);

        $this->clock->modify('2027-04-05 00:00:00 +03:00');
        $debts = $this->call('GET', $registry.'&debtOnly=1', token: $actor);
        self::assertCount(1, $debts['items']);
        self::assertEquals(90000, $debts['items'][0]['debtAmount']);
        self::assertEquals(90000, $debts['totals']['remaining']);
        $summary = $this->call('GET', '/api/accruals/debt-summary?'.$scope, token: $actor);
        self::assertEquals(90000, $summary['rentDue']);

        $this->call('PUT', $contract, [...$body, 'paymentPeriod' => 'month']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testChangingPaymentDayUpdatesTheCurrentRentDebtOnBothContractEndpoints(): void
    {
        $this->clock->modify('2027-01-24 23:59:59 +03:00');
        $body = [...$this->body(), 'isSigned' => true];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $contract = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseStatusCodeSame(201);
        $contractPath = '/api/contracts/'.$contract['id'];
        $actor = $this->token('ROLE_DIRECTOR');
        $scope = 'periodMonth=2027-01-01&objectId='.$body['objectId'];
        $reportPath = '/api/accruals?'.$scope;
        $oldPeriod = $this->call('GET', $contractPath.'/accruals?periodMonth=2026-12-01')['items'][0];
        $original = $this->call('GET', $reportPath.'&debtOnly=1', token: $actor)['items'][0];
        self::assertSame('2027-01-05', $original['paymentDueDate']);
        $this->call('POST', $contractPath.'/accruals/'.$original['id'].'/payments', ['amount' => '1500', 'paymentDate' => '2027-01-24'], $actor);
        self::assertResponseStatusCodeSame(201);

        $this->call('PUT', $contractPath, [...$body, 'paymentDueDay' => 25]);
        self::assertResponseIsSuccessful();
        $before = $this->call('GET', $reportPath.'&unpaidOnly=1', token: $actor)['items'][0];
        self::assertSame('2027-01-25', $before['paymentDueDate']);
        self::assertEquals(8500, $before['remainingAmount']);
        self::assertEquals(0, $before['debtAmount']);
        self::assertSame([], $this->call('GET', $reportPath.'&debtOnly=1', token: $actor)['items']);
        $summary = $this->call('GET', '/api/accruals/debt-summary?'.$scope, token: $actor);
        self::assertEquals(0, $summary['rentDue']);
        $historical = $this->call('GET', $contractPath.'/accruals?periodMonth=2026-12-01')['items'][0];
        self::assertSame($oldPeriod['paymentDueDate'], $historical['paymentDueDate']);

        $this->clock->sleep(1);
        $onDueDay = $this->call('GET', $reportPath.'&debtOnly=1', token: $actor)['items'][0];
        self::assertTrue($onDueDay['paymentDueReached']);
        self::assertEquals(8500, $onDueDay['debtAmount']);

        $this->call('PUT', $contractPath.'/amendment', [
            'renterId' => $body['renterId'], 'monthlyPayment' => $body['monthlyPayment'],
            'expiryDate' => $body['expiryDate'], 'paymentDueDay' => 26,
        ]);
        self::assertResponseIsSuccessful();
        $amended = $this->call('GET', $reportPath.'&unpaidOnly=1', token: $actor)['items'][0];
        self::assertSame('2027-01-26', $amended['paymentDueDate']);
        self::assertEquals(0, $amended['debtAmount']);
        self::assertEquals(8500, $amended['remainingAmount']);
    }

    public function testDebtTableTotalsSumMonetaryRowsAcrossFilteredPages(): void
    {
        $body = [...$this->body(),
            'isSigned' => true,
            'expiryDate' => '2027-10-31',
            'monthlyPayment' => '100.01',
            'securityPayment' => '20.50',
            'utilityPayment' => 'variable',
        ];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseStatusCodeSame(201);
        $contract = '/api/contracts/'.$signed['id'].'/accruals';
        $director = $this->token('ROLE_DIRECTOR');
        for ($month = 3; $month <= 10; ++$month) {
            $this->call('POST', $contract, ['periodMonth' => sprintf('2027-%02d-01', $month)], $director);
            self::assertResponseStatusCodeSame(201);
        }

        $february = $this->call('GET', $contract.'?periodMonth=2027-02-01&accrualType=rent')['items'][0];
        $january = $this->call('GET', $contract.'?periodMonth=2027-01-01&accrualType=rent')['items'][0];
        $this->call('POST', $contract.'/'.$january['id'].'/payments', ['full' => true], $director);
        self::assertResponseStatusCodeSame(201);
        $this->call('POST', $contract.'/'.$february['id'].'/corrections', ['type' => 'discount', 'amount' => '90.07', 'expectedAmount' => '100.01'], $director);
        self::assertResponseStatusCodeSame(204);
        foreach (['07' => '3.05', '08' => '4.00', '09' => '5.00', '10' => '8.00'] as $day => $amount) {
            $this->call('POST', $contract.'/'.$february['id'].'/payments', ['amount' => $amount, 'paymentDate' => '2027-02-'.$day], $director);
            self::assertResponseStatusCodeSame(201);
        }

        $single = $this->call('GET', $contract.'?accrualId='.$february['id'], token: $director);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $single['total']);
        self::assertSame($february['id'], $single['items'][0]['id']);
        self::assertSame('70.02', $single['items'][0]['remainingAmount']);
        self::assertCount(4, $single['items'][0]['payments']);
        $missing = $this->call('GET', $contract.'?accrualId=2147483647', token: $director);
        self::assertResponseIsSuccessful();
        self::assertSame([], $missing['items']);

        $december = $this->call('GET', $contract.'?periodMonth=2026-12-01&accrualType=rent')['items'][0];
        self::assertSame('2027-02-15', $december['paymentDueDate']);
        $path = '/api/accruals?allPeriods=1&objectId='.$body['objectId'];
        $beforeDeadline = $this->call('GET', $path.'&unpaidOnly=0', token: $director);
        self::assertSame('90.52', $beforeDeadline['totals']['remaining']);
        $this->clock->modify('2027-02-15 00:00:00 +03:00');
        $first = $this->call('GET', $path.'&unpaidOnly=0&page=1', token: $director);
        $second = $this->call('GET', $path.'&unpaidOnly=0&page=2', token: $director);
        self::assertCount(20, $first['items']);
        self::assertCount(3, $second['items']);
        self::assertSame(['charged' => '1110.67', 'paid' => '120.06', 'remaining' => '190.53'], $first['totals']);
        self::assertSame($first['totals'], $second['totals']);

        $unpaid = $this->call('GET', $path.'&unpaidOnly=1', token: $director);
        self::assertSame(['charged' => '1010.66', 'paid' => '20.05', 'remaining' => '190.53'], $unpaid['totals']);
        $selectedPeriod = $this->call('GET', '/api/accruals?periodMonth=2027-02-01&accrualType=rent&objectId='.$body['objectId'], token: $director);
        self::assertSame(['charged' => '90.07', 'paid' => '20.05', 'remaining' => '70.02'], $selectedPeriod['totals']);
        $utility = $this->call('GET', $path.'&accrualType=utility', token: $director);
        self::assertSame(11, $utility['total']);
        self::assertSame(['charged' => '0', 'paid' => '0', 'remaining' => '0'], $utility['totals']);

        $this->client->request(
            'GET',
            '/api/accruals/debts/export?allPeriods=1&unpaidOnly=0&accrualType=rent&columns=amount,payment,remainingAmount&objectId='.$body['objectId'],
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$director],
        );
        self::assertResponseIsSuccessful();
        $file = tempnam(sys_get_temp_dir(), 'test-numeric-accruals-xlsx-');
        $zip = new \ZipArchive();
        try {
            file_put_contents($file, $this->client->getInternalResponse()->getContent());
            self::assertTrue($zip->open($file));
            $sheet = new \DOMDocument();
            self::assertTrue($sheet->loadXML($zip->getFromName('xl/worksheets/sheet1.xml')));
            $xml = new \DOMXPath($sheet);
            $xml->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

            foreach (['A' => '1090.17', 'B' => '120.06', 'C' => '170.03'] as $column => $total) {
                $cells = $xml->query(sprintf('//s:row[@r > 1]/s:c[starts-with(@r, "%s") and @t="n"]/s:v', $column));
                self::assertSame(11, $cells->length);
                $sum = '0';
                foreach ($cells as $cell) {
                    $sum = bcadd($sum, $cell->textContent, 2);
                }
                self::assertSame($total, $sum);
            }

            self::assertSame('Начислено, руб', $xml->evaluate('string(//s:c[@r="A1"])'));
            self::assertSame('Оплачено, руб', $xml->evaluate('string(//s:c[@r="B1"])'));
            self::assertSame('Долг, руб', $xml->evaluate('string(//s:c[@r="C1"])'));
            self::assertSame('Оплатить до', $xml->evaluate('string(//s:c[@r="D1"])'));
            self::assertFalse($zip->getFromName('xl/worksheets/sheet2.xml'));
            self::assertSame(1.0, $xml->evaluate('count(//s:row[@r > 1]/s:c[2][@t="n" and s:v="20.05"])'));
            $zip->close();

            $this->client->request(
                'GET',
                '/api/accruals/export?allPeriods=1&unpaidOnly=0&accrualType=rent&columns=amount,payment,remainingAmount&objectId='.$body['objectId'],
                server: ['HTTP_AUTHORIZATION' => 'Bearer '.$director],
            );
            self::assertResponseIsSuccessful();
            file_put_contents($file, $this->client->getInternalResponse()->getContent());
            self::assertTrue($zip->open($file));
            self::assertTrue($sheet->loadXML($zip->getFromName('xl/worksheets/sheet1.xml')));
            $xml = new \DOMXPath($sheet);
            $xml->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            self::assertFalse($zip->getFromName('xl/worksheets/sheet2.xml'));
            self::assertSame(15.0, $xml->evaluate('count(//s:row)'));
            self::assertSame('Оплачено, руб', $xml->evaluate('string(//s:c[@r="B1"])'));
            self::assertSame('Дата оплаты', $xml->evaluate('string(//s:c[@r="C1"])'));
            self::assertSame('Долг, руб', $xml->evaluate('string(//s:c[@r="D1"])'));
            self::assertSame('Комментарий', $xml->evaluate('string(//s:c[@r="E1"])'));

            $dated = $xml->query('//s:row[s:c[3]/s:v]');
            self::assertCount(5, $dated);
            $paymentByDate = [];
            foreach ($dated as $row) {
                self::assertSame('n', $xml->evaluate('string(s:c[3]/@t)', $row));
                $paymentByDate[$xml->evaluate('string(s:c[3]/s:v)', $row)][] = $xml->evaluate('string(s:c[2]/s:v)', $row);
            }
            self::assertSame(['3.05'], $paymentByDate[46425]);
            self::assertSame(['4.00'], $paymentByDate[46426]);
            self::assertSame(['5.00'], $paymentByDate[46427]);
            self::assertEqualsCanonicalizing(['8.00', '100.01'], $paymentByDate[46428]);
            self::assertStringContainsString('formatCode="dd.mm.yyyy"', $zip->getFromName('xl/styles.xml'));

            foreach (['A' => '1090.17', 'B' => '120.06', 'D' => '170.03'] as $column => $total) {
                $sum = '0';
                foreach ($xml->query(sprintf('//s:row[@r > 1]/s:c[starts-with(@r, "%s") and @t="n"]/s:v', $column)) as $cell) {
                    $sum = bcadd($sum, $cell->textContent, 2);
                }
                self::assertSame($total, $sum);
            }
            self::assertStringContainsString('СКИДКА (10 %)', $sheet->textContent);
            self::assertStringContainsString('Полностью', $sheet->textContent);
            $zip->close();
        } finally {
            unlink($file);
        }
    }

    public function testManualAccrualSelectionCreatesOnlyRequestedTypesAndRejectsStalePairs(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'securityPayment' => '55000', 'utilityPayment' => 'variable', 'expiryDate' => '2027-05-31'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'].'/accruals';
        $admin = $this->token('ROLE_ADMIN');
        $accountant = $this->token('ROLE_ACCOUNTANT');
        $read = fn (): array => $this->call('GET', $path, token: $accountant);
        $types = fn (string $period): array => array_column($this->call('GET', $path.'?periodMonth='.$period)['items'], 'accrualType');
        $deposit = array_column($read()['items'], 'id', 'accrualType')['securityDeposit'];
        $this->call('DELETE', $path.'/'.$deposit, token: $admin);
        self::assertResponseStatusCodeSame(204);
        $march = '2027-03-01';
        $april = '2027-04-01';
        $may = '2027-05-01';
        $this->call('POST', $path, ['periodMonth' => $march, 'type' => 'rent'], $accountant);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['rent'], $types($march));
        $this->call('POST', $path, ['periodMonth' => $april, 'type' => 'utility'], $accountant);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['utility'], $types($april));
        $list = $read();
        self::assertTrue($list['canChargeDeposit']);
        self::assertSame([$april, $may], $list['accrualPeriodsByType']['rent']);
        self::assertSame([$march, $may], $list['accrualPeriodsByType']['utility']);
        self::assertSame([$may], $list['accrualPeriodsByType']['both']);
        foreach (['rent', 'both'] as $type) {
            $this->call('POST', $path, ['periodMonth' => $march, 'type' => $type], $admin);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(['rent'], $types($march));
        }
        $this->call('POST', $path, ['periodMonth' => $may, 'type' => 'invalid'], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->call('POST', $path, ['periodMonth' => $may, 'type' => 'rent']);
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', $path, ['periodMonth' => $may, 'type' => 'both'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertEqualsCanonicalizing(['rent', 'utility'], $types($may));
        $this->call('POST', $path.'/security-deposit');
        self::assertResponseStatusCodeSame(201);
        self::assertFalse($read()['canChargeDeposit']);
        $this->call('POST', $path, ['periodMonth' => $march], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertEqualsCanonicalizing(['rent', 'utility'], $types($march));
    }

    public function testCanAddAnAvailableRentalMonthManually(): void
    {
        $body = [...$this->body(),
            'isSigned' => true,
            'expiryDate' => '2027-04-15',
            'monthlyPayment' => '10000.01',
            'utilityPayment' => 'variable',
            'securityPayment' => '10000',
        ];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseStatusCodeSame(201);
        $contract = '/api/contracts/'.$signed['id'];
        $path = $contract.'/accruals';
        $accountant = $this->token('ROLE_ACCOUNTANT');
        $director = $this->token('ROLE_DIRECTOR');
        $superAdmin = $this->token('ROLE_SUPER_ADMIN');

        self::assertFalse($this->call('GET', $path)['canAddAccrual']);
        foreach ([$accountant, $director, $superAdmin] as $token) {
            $list = $this->call('GET', $path.'?sort=periodMonth', token: $token);
            self::assertTrue($list['canAddAccrual']);
            self::assertSame('2027-03-01', $list['nextAccrualPeriod']);
            self::assertSame(['2027-03-01', '2027-04-01'], $list['availableAccrualPeriods']);
        }
        $this->call('POST', $path, ['periodMonth' => '2027-03-01']);
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', $path, ['periodMonth' => '2027-03-02'], $accountant);
        self::assertResponseStatusCodeSame(422);
        $this->call('POST', $path, ['periodMonth' => '2027-05-01'], $accountant);
        self::assertResponseStatusCodeSame(409);
        $this->call('POST', $path, ['periodMonth' => '2027-04-01'], $accountant);
        self::assertResponseStatusCodeSame(201);
        $this->call('POST', $path, ['periodMonth' => '2027-04-01'], $director);
        self::assertResponseStatusCodeSame(409);

        $list = $this->call('GET', $path, token: $accountant);
        $added = array_values(array_filter($list['items'], static fn (array $row): bool => '2027-04-01' === $row['periodMonth']));
        self::assertCount(2, $added);
        self::assertSame(['5000.01', null], array_column($added, 'amount'));
        self::assertSame('unpaid', $added[1]['utility']['status']);
        self::assertSame('2027-03-01', $list['nextAccrualPeriod']);
        self::assertSame(['2027-03-01'], $list['availableAccrualPeriods']);
        $this->call('POST', $path, ['periodMonth' => '2027-03-01'], $director);
        self::assertResponseStatusCodeSame(201);
        self::assertNull($this->call('GET', $path, token: $director)['nextAccrualPeriod']);
        $history = $this->call('GET', $contract.'/history')['items'];
        $creation = current(array_filter(
            $history,
            static fn (array $row): bool => 'accrual_created' === $row['type'] && '2027-04-01' === $row['details']['periodMonth'],
        ));
        self::assertSame($this->call('GET', '/api/auth/me', token: $accountant)['id'], $creation['actor']['id']);
    }

    public function testManualAccrualFillsOnlyTheMissingTypeInTheContractAndReport(): void
    {
        $body = [...$this->body(),
            'isSigned' => true,
            'contractDate' => '2026-12-16',
            'expiryDate' => '2027-04-15',
            'monthlyPayment' => '10000.01',
            'utilityPayment' => 'variable',
        ];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseStatusCodeSame(201);
        $path = '/api/contracts/'.$signed['id'].'/accruals';
        $accountant = $this->token('ROLE_ACCOUNTANT');
        $director = $this->token('ROLE_DIRECTOR');

        $contractMonth = fn (string $month): array => array_column(
            $this->call('GET', $path.'?periodMonth='.$month, token: $accountant)['items'],
            null,
            'accrualType',
        );
        $reportMonth = fn (string $month): array => $this->call(
            'GET',
            '/api/accruals/report?objectId='.$body['objectId'].'&periodMonth='.$month,
            token: $accountant,
        )['items'][0];

        $december = $contractMonth('2026-12-01');
        $january = $contractMonth('2027-01-01');
        $february = $contractMonth('2027-02-01');
        $this->call('PUT', $path.'/'.$december['utility']['id'].'/utility/partial', token: $accountant);
        self::assertResponseStatusCodeSame(204);
        $this->call('PUT', $path.'/'.$february['utility']['id'].'/utility/cancelled', token: $director);
        self::assertResponseStatusCodeSame(204);
        $this->call('POST', $path.'/'.$january['rent']['id'].'/corrections', ['type' => 'discount', 'amount' => '0', 'expectedAmount' => '10000.01'], $director);
        self::assertResponseStatusCodeSame(204);

        $connection = $this->em->getConnection();
        $connection->delete('contract_accruals', ['id' => $december['rent']['id']]);
        $connection->delete('contract_history_events', [
            'contract_id' => $signed['id'],
            'period_month' => '2026-12-01',
            'action' => ContractHistoryAction::AccrualCreated->value,
        ]);
        $connection->delete('contract_accruals', ['id' => $january['utility']['id']]);
        $connection->delete('contract_history_events', [
            'contract_id' => $signed['id'],
            'period_month' => '2027-01-01',
            'action' => ContractHistoryAction::UtilityAccrualCreated->value,
        ]);
        $list = $this->call('GET', $path, token: $accountant);
        self::assertSame(['2026-12-01', '2027-01-01', '2027-03-01', '2027-04-01'], $list['availableAccrualPeriods']);
        self::assertSame('2027-03-01', $list['nextAccrualPeriod']);
        self::assertTrue($reportMonth('2026-12-01')['canAddAccrual']);
        self::assertTrue($reportMonth('2027-01-01')['canAddAccrual']);
        self::assertFalse($reportMonth('2027-02-01')['canAddAccrual']);

        $this->call('POST', $path, ['periodMonth' => '2026-12-01'], $accountant);
        self::assertResponseStatusCodeSame(201);
        $decemberResult = $contractMonth('2026-12-01');
        self::assertSame('10000.01', $decemberResult['rent']['amount']);
        self::assertSame($december['utility']['id'], $decemberResult['utility']['id']);
        self::assertSame('partial', $decemberResult['utility']['utility']['status']);
        self::assertFalse($reportMonth('2026-12-01')['canAddAccrual']);

        $this->call('POST', $path, ['periodMonth' => '2027-01-01'], $accountant);
        self::assertResponseStatusCodeSame(201);
        $januaryResult = $contractMonth('2027-01-01');
        self::assertSame($january['rent']['id'], $januaryResult['rent']['id']);
        self::assertSame('0', $januaryResult['rent']['amount']);
        self::assertSame('discount', $januaryResult['rent']['adjustment']);
        self::assertSame('unpaid', $januaryResult['utility']['utility']['status']);
        self::assertFalse($reportMonth('2027-01-01')['canAddAccrual']);

        foreach (['2026-12-01', '2027-01-01', '2027-02-01'] as $month) {
            $this->call('POST', $path, ['periodMonth' => $month], $accountant);
            self::assertResponseStatusCodeSame(409);
        }
        self::assertSame('cancelled', $contractMonth('2027-02-01')['utility']['utility']['status']);

        $connection->delete('contract_accruals', ['id' => $february['utility']['id']]);
        $connection->delete('contract_history_events', [
            'contract_id' => $signed['id'],
            'period_month' => '2027-02-01',
            'action' => ContractHistoryAction::UtilityAccrualCreated->value,
        ]);
        self::assertFalse($reportMonth('2027-02-01')['canAddAccrual']);
        self::assertNotContains('2027-02-01', $this->call('GET', $path, token: $accountant)['availableAccrualPeriods']);
        $this->call('POST', $path, ['periodMonth' => '2027-02-01'], $accountant);
        self::assertResponseStatusCodeSame(409);
    }

    public function testMonthlyWorkerUsesMoscowMonthAndOnlyFillsThatMonth(): void
    {
        $this->clock->modify('2027-01-31 23:59:59');
        $create = function (array $overrides): int {
            $body = [...$this->body(),
                'contractDate' => '2027-02-10',
                'expiryDate' => '2027-02-28',
                'monthlyPayment' => '10000.01',
                ...$overrides,
            ];
            $preview = $this->call('POST', '/api/contracts/signing-preview', [...$body, 'isSigned' => true]);
            self::assertResponseIsSuccessful();
            $signed = $this->call('POST', '/api/contracts', [...$body, 'isSigned' => true, 'signingConfirmation' => $preview['confirmation']]);
            self::assertResponseStatusCodeSame(201);

            return $signed['id'];
        };
        $current = $create(['utilityPayment' => 'variable', 'securityPayment' => '500']);
        $next = $create(['contractDate' => '2027-03-01', 'expiryDate' => '2027-03-31']);
        $draft = $this->call('POST', '/api/contracts', [...$this->body(), 'contractDate' => '2027-02-01']);
        self::assertResponseStatusCodeSame(201);
        $db = $this->em->getConnection();
        $past = $create(['contractDate' => '2026-12-01', 'expiryDate' => '2026-12-31']);
        $db->delete('contract_accruals', ['contract_id' => $past]);
        $rows = fn (int $id): array => $db->fetchAllAssociative(
            'SELECT id, period_month, period_start, period_end, amount::text, utility_status, is_security_deposit
             FROM contract_accruals WHERE contract_id = ? ORDER BY id',
            [$id],
        );

        $command = new CommandTester((new Application(self::$kernel))->find('app:accruals:monthly'));
        $deposit = $rows($current);
        self::assertSame([true], array_column($deposit, 'is_security_deposit'));
        self::assertSame(0, $command->execute([]));
        self::assertSame($deposit, $rows($current));
        self::assertSame([], $rows($past));

        $this->clock->sleep(1);
        self::assertSame(0, $command->execute([]));
        $posted = $rows($current);
        self::assertSame($deposit[0], $posted[0]);
        self::assertSame([true, false, false], array_column($posted, 'is_security_deposit'));
        self::assertSame(['2027-02-01', '2027-02-01'], array_column(array_slice($posted, 1), 'period_month'));
        self::assertSame(['2027-02-10', '2027-02-10'], array_column(array_slice($posted, 1), 'period_start'));
        self::assertSame(['2027-02-28', '2027-02-28'], array_column(array_slice($posted, 1), 'period_end'));
        self::assertSame('6785.72', $posted[1]['amount']);
        self::assertSame('unpaid', $posted[2]['utility_status']);
        self::assertSame([], $rows($draft['id']));
        self::assertSame([], $rows($past));
        self::assertSame([], $rows($next));

        $this->clock->modify('2027-02-28 12:00:00');
        self::assertSame(0, $command->execute([]));
        self::assertSame($posted, $rows($current));
    }

    public function testMonthlyWorkerKeepsCorrectionsAndCancelledUtilityAndUsesTheRateAtMonthStart(): void
    {
        $db = $this->em->getConnection();
        $this->clock->modify('2026-12-07 12:00:00');
        $create = function (string $start = '2026-12-01') use ($db): int {
            $body = [...$this->body(), 'contractDate' => $start, 'utilityPayment' => 'variable'];
            $draft = $this->call('POST', '/api/contracts', $body);
            self::assertResponseStatusCodeSame(201);
            $db->update('contracts', ['is_signed' => 'true'], ['id' => $draft['id']]);

            return $draft['id'];
        };
        $utilityOnly = $create('2026-12-15');
        $discounted = $create();
        $cancelled = $create();
        $month = '2026-12-01';
        $db->executeStatement(
            <<<'SQL'
                INSERT INTO contracts_history
                SELECT (jsonb_populate_record(NULL::contracts_history,
                    to_jsonb(c) || jsonb_build_object('monthly_payment', 12500,
                        'valid_from', '2026-11-29 21:00:00'::timestamp,
                        'valid_to', '2026-12-02 00:00:00'::timestamp))).*
                FROM contracts c WHERE c.id = ?
                SQL,
            [$utilityOnly],
        );
        $utilityId = $db->fetchOne(
            "INSERT INTO contract_accruals (contract_id, period_month, period_start, period_end, utility_status)
             VALUES (?, ?, '2026-12-15', '2026-12-31', 'partial') RETURNING id",
            [$utilityOnly, $month],
        );
        $rentId = $db->fetchOne(
            "INSERT INTO contract_accruals (contract_id, period_month, period_start, period_end, monthly_payment, amount)
             VALUES (?, ?, ?, '2026-12-31', 10000, 10000) RETURNING id",
            [$discounted, $month, $month],
        );
        $director = $this->token('ROLE_DIRECTOR');
        $this->call('POST', "/api/contracts/$discounted/accruals/$rentId/corrections", ['type' => 'discount', 'amount' => '0', 'expectedAmount' => '10000'], $director);
        self::assertResponseStatusCodeSame(204);
        static::getContainer()->get('event_dispatcher')->dispatch(new ContractHistoryEvent(
            $cancelled,
            ContractHistoryAction::UtilityAccrualCancelled,
            null,
            $month,
        ));

        $command = new CommandTester((new Application(self::$kernel))->find('app:accruals:monthly'));
        self::assertSame(0, $command->execute([]));
        $list = fn (int $id): array => array_column($this->call('GET', "/api/contracts/$id/accruals?periodMonth=$month", token: $director)['items'], null, 'accrualType');
        $utilityOnlyRows = $list($utilityOnly);
        self::assertSame('12500.00', $utilityOnlyRows['rent']['amount']);
        self::assertSame((int) $utilityId, $utilityOnlyRows['utility']['id']);
        self::assertSame('partial', $utilityOnlyRows['utility']['utility']['status']);
        $discountedRows = $list($discounted);
        self::assertSame((int) $rentId, $discountedRows['rent']['id']);
        self::assertSame('0', $discountedRows['rent']['amount']);
        self::assertSame('unpaid', $discountedRows['utility']['utility']['status']);
        self::assertSame(['rent'], array_keys($list($cancelled)));
    }

    public function testDraftAndTheMonthAfterTheEffectiveEndAreUnavailable(): void
    {
        $body = [...$this->body(), 'expiryDate' => '2027-02-28'];
        $draft = $this->call('POST', '/api/contracts', $body);
        $path = '/api/contracts/'.$draft['id'].'/accruals';
        $director = $this->token('ROLE_DIRECTOR');
        $this->call('POST', $path, ['periodMonth' => '2027-02-01'], $director);
        self::assertResponseStatusCodeSame(409);
        self::assertNull($this->call('GET', $path, token: $director)['nextAccrualPeriod']);

        [$path] = $this->accrualPaths(['expiryDate' => '2027-02-28']);
        $list = $this->call('GET', $path, token: $director);
        self::assertTrue($list['canAddAccrual']);
        self::assertNull($list['nextAccrualPeriod']);
        self::assertSame([], $list['availableAccrualPeriods']);
        $this->call('POST', $path, ['periodMonth' => '2027-03-01'], $director);
        self::assertResponseStatusCodeSame(409);
    }

    public function testAdminRemovesOnlyUnpaidAccrualsAndDepositCanBeReissuedOnce(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'securityPayment' => '55000', 'utilityPayment' => 'variable'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'].'/accruals';
        $admin = $this->token('ROLE_ADMIN');
        $read = fn (): array => $this->call('GET', $path.'?periodMonth=2027-02-01', token: $admin);
        $items = array_column($read()['items'], null, 'accrualType');
        $deposit = $path.'/'.$items['securityDeposit']['id'];
        $rent = $path.'/'.$items['rent']['id'];
        $utility = $path.'/'.$items['utility']['id'];
        $this->call('DELETE', $deposit, token: $this->token('ROLE_DIRECTOR'));
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', $deposit.'/payments', ['amount' => '100', 'paymentDate' => '2027-02-10'], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->call('POST', $rent.'/deposit-credit', token: $admin);
        self::assertResponseStatusCodeSame(201);
        $this->call('PUT', $utility.'/utility/partial', token: $admin);
        self::assertResponseStatusCodeSame(204);
        foreach ([$deposit, $rent, $utility] as $url) {
            $this->call('DELETE', $url, token: $admin);
            self::assertResponseStatusCodeSame(409);
        }
        $paid = array_column($read()['items'], null, 'accrualType');
        self::assertSame([false, false, false], array_column($paid, 'canDeleteAccrual'));
        foreach (['rent', 'securityDeposit'] as $type) {
            $row = $paid[$type];
            $this->call('DELETE', $path.'/'.$row['id'].'/payments/'.$row['payments'][0]['id'], token: $admin);
            self::assertResponseStatusCodeSame(204);
        }
        $this->call('DELETE', $deposit, token: $admin);
        self::assertResponseStatusCodeSame(204);
        $missing = $read()['securityBalance'];
        self::assertTrue($missing['missing']);
        self::assertSame('55000', $missing['debt']);
        self::assertSame('0', $missing['charged']);
        self::assertSame('0', $missing['available']);
        $viewer = $this->token('ROLE_TECHNICIAN');
        self::assertSame($missing, $this->call('GET', '/api/contracts/'.$signed['id'], token: $viewer)['securityBalance']);
        $filtered = $this->call('GET', $path.'?accrualType=rent&periodMonth=2027-03-01', token: $viewer);
        self::assertFalse($filtered['canChargeDeposit']);
        self::assertSame($missing, $filtered['securityBalance']);
        $director = $this->token('ROLE_DIRECTOR');
        $summary = fn (string $filter = ''): array => $this->call('GET', '/api/accruals/debt-summary?objectId='.$body['objectId'].$filter, token: $director);
        $widget = fn (): array => $this->call('GET', '/api/accruals/report/summary?objectId='.$body['objectId'], token: $director);
        self::assertSame(1, $widget()['depositMissing']);
        $all = $summary();
        self::assertEquals(55000, $all['depositDue']);
        self::assertEquals($all['rentDue'] + 55000, $all['remaining']);
        self::assertSame([$body['objectId']], array_column($all['objectDebts'], 'id'));
        self::assertEquals($all['remaining'], $all['objectDebts'][0]['amount']);
        $onlyDeposit = $summary('&accrualType=securityDeposit&allPeriods=1');
        self::assertEquals(55000, $onlyDeposit['remaining']);
        self::assertEquals(0, $onlyDeposit['charged']);
        self::assertEquals(0, $summary('&accrualType=rent')['depositDue']);
        self::assertEquals(0, $summary('&renterId=2147483647')['depositDue']);
        self::assertEquals(0, $summary('&periodMonth=2000-01-01')['depositDue']);
        $this->call('POST', $deposit.'/payments', ['full' => true], $admin);
        self::assertResponseStatusCodeSame(404);
        $reissue = $path.'/security-deposit';
        $this->call('POST', $reissue, token: $this->token('ROLE_TECHNICIAN'));
        self::assertResponseStatusCodeSame(403);
        foreach (['ROLE_ACCOUNTANT', 'ROLE_LAWYER', 'ROLE_DIRECTOR', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'] as $role) {
            $token = $this->token($role);
            self::assertTrue($this->call('GET', $path, token: $token)['canChargeDeposit']);
            $this->call('POST', $reissue, token: $token);
            self::assertResponseStatusCodeSame(201);
            $this->call('POST', $reissue, token: $token);
            self::assertResponseStatusCodeSame(409);
            $list = $read();
            self::assertFalse($list['canChargeDeposit']);
            self::assertFalse($list['securityBalance']['missing']);
            self::assertEquals(55000, $summary()['depositDue']);
            self::assertSame(0, $widget()['depositMissing']);
            self::assertEquals(55000, $list['securityBalance']['debt']);
            $new = array_column($list['items'], null, 'accrualType')['securityDeposit'];
            self::assertNotSame($items['securityDeposit']['id'], $new['id']);
            $this->call('DELETE', $path.'/'.$new['id'], token: $admin);
            self::assertResponseStatusCodeSame(204);
        }
    }

    public function testHistoryRetainsAllThreeDeletionsWithAuthorAndEffectiveAmountsAfterReissue(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'contractDate' => '2027-02-01', 'utilityPayment' => 'variable', 'securityPayment' => '32783'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'];
        $admin = $this->token('ROLE_ADMIN');
        $actorId = $this->call('GET', '/api/auth/me', token: $admin)['id'];
        $rows = array_column($this->call('GET', $path.'/accruals', token: $admin)['items'], null, 'accrualType');
        $this->call('POST', $path.'/accruals/'.$rows['rent']['id'].'/corrections', [
            'type' => 'manual', 'expectedAmount' => '10000', 'amount' => '1000',
        ], $admin);
        self::assertResponseStatusCodeSame(204);
        foreach (['rent', 'utility', 'securityDeposit'] as $type) {
            $url = $path.'/accruals/'.$rows[$type]['id'];
            $this->call('DELETE', $url, token: $admin);
            self::assertResponseStatusCodeSame(204);
            $this->call('DELETE', $url, token: $admin);
            self::assertResponseStatusCodeSame(404);
        }

        $command = new CommandTester((new Application(self::$kernel))->find('app:accruals:monthly'));
        self::assertSame(0, $command->execute([]));
        self::assertSame(3, $this->call('GET', $path.'/accruals')['total']);
        $history = $this->call('GET', $path.'/history')['items'];
        $deleted = array_filter($history, static fn (array $event): bool => in_array($event['type'], ['accrual_deleted', 'utility_accrual_deleted'], true));
        self::assertCount(3, $deleted);
        $amounts = [];
        foreach ($deleted as $event) {
            self::assertSame($actorId, $event['actor']['id']);
            self::assertNotEmpty($event['validFrom']);
            $details = $event['details'];
            $amounts[$event['type'].'/'.($details['periodMonth'] ?? 'deposit')] = $details['amount'];
        }
        self::assertEquals(1000, $amounts['accrual_deleted/2027-02-01']);
        self::assertEquals(32783, $amounts['accrual_deleted/deposit']);
        self::assertArrayHasKey('utility_accrual_deleted/2027-02-01', $amounts);
        self::assertNull($amounts['utility_accrual_deleted/2027-02-01']);
    }

    public function testDeletedRowsLeaveReportsAndOnlyCurrentMonthIsAutomaticallyReissued(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'utilityPayment' => 'variable'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'].'/accruals';
        $admin = $this->token('ROLE_ADMIN');
        $list = fn (): array => $this->call('GET', $path, token: $admin);
        $old = $list()['items'];
        foreach ($old as $row) {
            self::assertTrue($row['canDeleteAccrual']);
            $this->call('DELETE', $path.'/'.$row['id'], token: $admin);
            self::assertResponseStatusCodeSame(204);
        }
        self::assertSame([], $list()['items']);
        self::assertSame(0, $this->call('GET', '/api/accruals?allPeriods=1&objectId='.$body['objectId'])['total']);
        $command = new CommandTester((new Application(self::$kernel))->find('app:accruals:monthly'));
        self::assertSame(0, $command->execute([]));
        $new = $list()['items'];
        self::assertSame(['2027-02-01', '2027-02-01'], array_column($new, 'periodMonth'));
        $rent = array_column($new, null, 'accrualType')['rent'];
        self::assertEquals(10000, $rent['amount']);
        self::assertSame('2027-02-01', $rent['periodStart']);
        self::assertSame('2027-02-28', $rent['periodEnd']);
        self::assertSame(0, $command->execute([]));
        self::assertSame(array_column($new, 'id'), array_column($list()['items'], 'id'));
        self::assertSame([], array_intersect(array_column($old, 'id'), array_column($new, 'id')));
        $this->call('DELETE', $path.'/'.$rent['id'], token: $admin);
        self::assertResponseStatusCodeSame(204);
        $this->call('PUT', '/api/contracts/'.$signed['id'].'/amendment', [
            'renterId' => $body['renterId'], 'monthlyPayment' => '110000', 'expiryDate' => $body['expiryDate'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $command->execute([]));
        self::assertEquals(110000, array_column($list()['items'], 'amount', 'accrualType')['rent']);
        $this->call('POST', $path, ['periodMonth' => '2026-12-01'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(4, $list()['total']);
    }

    public function testDailyRunRestoresTheAmendedFullMonthBeforeIndexation(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'utilityPayment' => 'variable', 'monthlyPayment' => '55000'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'];
        $admin = $this->token('ROLE_ADMIN');
        $read = fn (): array => array_column($this->call('GET', $path.'/accruals?periodMonth=2027-02-01', token: $admin)['items'], null, 'accrualType');
        $this->call('PUT', $path.'/amendment', ['renterId' => $body['renterId'], 'monthlyPayment' => '110000', 'expiryDate' => $body['expiryDate']]);
        self::assertResponseIsSuccessful();
        $this->call('POST', $path.'/indexation', [
            'increaseDate' => '2027-02-10', 'increasePercent' => '10',
            'currentMonthlyPayment' => '110000', 'newMonthlyPayment' => '121000',
        ]);
        self::assertResponseIsSuccessful();
        $before = $read();
        self::assertEquals(110000, $before['rent']['amount']);
        $this->call('DELETE', $path.'/accruals/'.$before['rent']['id'], token: $admin);
        self::assertResponseStatusCodeSame(204);
        $this->clock->sleep(86400);
        $command = new CommandTester((new Application(self::$kernel))->find('app:accruals:monthly'));
        self::assertSame(0, $command->execute([]));
        $after = $read();
        self::assertNotSame($before['rent']['id'], $after['rent']['id']);
        self::assertSame($before['utility']['id'], $after['utility']['id']);
        self::assertEquals(110000, $after['rent']['amount']);
    }

    public function testRateCorrectionProratesCurrentRentButIndexationStartsNextMonth(): void
    {
        $body = [...$this->body(), 'contractDate' => '2027-02-15', 'monthlyPayment' => '55000', 'isSigned' => true];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'];
        $this->call('POST', $path.'/accruals', ['periodMonth' => '2027-03-01'], $this->token('ROLE_ADMIN'));
        self::assertResponseStatusCodeSame(201);
        $this->call('PUT', $path, [...$body, 'monthlyPayment' => '110000']);
        self::assertResponseIsSuccessful();
        $amounts = fn (): array => array_column($this->call('GET', $path.'/accruals')['items'], 'amount', 'periodMonth');
        self::assertSame(['2027-03-01' => '110000.00', '2027-02-01' => '55000.00'], $amounts());
        $this->call('POST', $path.'/indexation', [
            'increaseDate' => '2027-02-20', 'increasePercent' => '10',
            'currentMonthlyPayment' => '110000', 'newMonthlyPayment' => '121000',
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(['2027-03-01' => '121000.00', '2027-02-01' => '55000.00'], $amounts());
    }

    public function testSignedContractRenamesTheSameSpaceWithoutChangingAccruals(): void
    {
        $body = [...$this->body(), 'isSigned' => true];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'];
        $before = $this->call('GET', $path.'/accruals');
        $this->call('PUT', $path, [...$body, 'spaceName' => '  Зал 38  ']);
        self::assertResponseIsSuccessful();
        $space = $this->call('GET', $path)['space'];
        self::assertSame('Зал 38', $space['name']);
        self::assertSame($signed['space']['id'], $space['id']);
        self::assertSame($signed['space']['square'], $space['square']);
        self::assertSame($before, $this->call('GET', $path.'/accruals'));
        self::assertSame('Зал 38', $this->call('PUT', $path, $body)['space']['name']);
    }

    public function testDepositFollowsContractAndKeepsReceiptsAndManualOverride(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'securityPayment' => '55000'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'];
        $admin = $this->token('ROLE_ADMIN');
        $read = fn (): array => $this->call('GET', $path.'/accruals?accrualType=securityDeposit', token: $admin);
        $deposit = $read()['items'][0];
        $url = $path.'/accruals/'.$deposit['id'];
        $this->call('POST', $url.'/payments', ['full' => true], $admin);
        self::assertResponseStatusCodeSame(201);
        $before = $this->clock->now();
        $this->clock->sleep(2);
        $updated = $this->call('PUT', $path, [...$body, 'securityPayment' => '110000']);
        self::assertResponseIsSuccessful();
        self::assertEquals(55000, $updated['securityBalance']['debt']);
        self::assertEquals(55000, static::getContainer()->get(ContractPaymentService::class)->securityBalanceAt($signed['id'], $before)['charged']);
        $list = $read();
        self::assertSame(1, $list['total']);
        self::assertSame($deposit['id'], $list['items'][0]['id']);
        self::assertEquals(110000, $list['items'][0]['amount']);
        self::assertTrue($list['items'][0]['canEditAmount']);
        self::assertFalse($list['items'][0]['canCorrect']);
        $this->call('POST', $url.'/corrections', ['type' => 'manual', 'expectedAmount' => '110000', 'amount' => '120000'], $admin);
        self::assertResponseStatusCodeSame(204);
        $updated = $this->call('PUT', $path, $body);
        self::assertEquals(65000, $updated['securityBalance']['debt']);
        self::assertEquals(120000, $read()['items'][0]['amount']);
        self::assertEquals(55000, $read()['securityBalance']['received']);
    }

    public function testDailyDepositCheckRestoresOnlyActiveContractsAndPreservesManualAmounts(): void
    {
        $admin = $this->token('ROLE_ADMIN');
        $create = function (array $changes = []) use ($admin): string {
            $body = [...$this->body(), 'isSigned' => true, 'securityPayment' => '55000', ...$changes];
            $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
            $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation'] ?? null]);
            self::assertResponseStatusCodeSame(201);
            $path = '/api/contracts/'.$signed['id'].'/accruals';
            $rows = $this->call('GET', $path.'?accrualType=securityDeposit')['items'];
            $this->call('DELETE', $path.'/'.$rows[0]['id'], token: $admin);
            self::assertResponseStatusCodeSame(204);

            return $path;
        };
        $current = $create(['expiryDate' => '2027-02-10']);
        $future = $create(['contractDate' => '2027-02-11']);
        $past = $create(['expiryDate' => '2027-02-09']);
        $terminated = $create();
        $this->call('PUT', str_replace('/accruals', '/annulment', $terminated), ['annulmentDate' => '2027-02-09']);
        self::assertResponseIsSuccessful();
        $draft = $this->call('POST', '/api/contracts', [...$this->body(), 'securityPayment' => '55000']);
        $read = fn (string $path): array => $this->call('GET', $path.'?accrualType=securityDeposit', token: $admin)['items'];
        $command = new CommandTester((new Application(self::$kernel))->find('app:accruals:monthly'));
        self::assertSame(0, $command->execute([]));
        foreach ([$future, $past, $terminated, '/api/contracts/'.$draft['id'].'/accruals'] as $path) {
            self::assertSame([], $read($path));
        }
        $rows = $read($current);
        self::assertCount(1, $rows);
        self::assertEquals(55000, $rows[0]['amount']);
        $this->clock->sleep(86400);
        self::assertSame(0, $command->execute([]));
        $rows = $read($future);
        self::assertCount(1, $rows);
        $id = $rows[0]['id'];
        $url = $future.'/'.$id;
        $this->call('POST', $url.'/payments', ['full' => true], $admin);
        self::assertResponseStatusCodeSame(201);
        // Reproduce a legacy charge that was not updated when the contract amount changed.
        $db = $this->em->getConnection();
        $db->update('contract_accruals', ['amount' => '27500', 'monthly_payment' => '27500'], ['id' => $id]);
        self::assertSame(0, $command->execute([]));
        self::assertSame(0, $command->execute([]));
        $rows = $read($future);
        self::assertCount(1, $rows);
        self::assertSame($id, $rows[0]['id']);
        self::assertEquals(55000, $rows[0]['amount']);
        self::assertCount(1, $rows[0]['payments']);
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM contract_accruals_correction WHERE contract_accrual_id = ? AND created_by_id IS NULL', [$id]));
        $this->call('POST', $url.'/corrections', ['type' => 'manual', 'expectedAmount' => '55000', 'amount' => '10000'], $admin);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $command->execute([]));
        self::assertEquals(10000, $read($future)[0]['amount']);
    }

    public function testDecreasingContractDepositNeverReducesTheCharge(): void
    {
        $body = [...$this->body(), 'isSigned' => true];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'];
        self::assertNull($signed['securityBalance']);
        $command = new CommandTester((new Application(self::$kernel))->find('app:accruals:monthly'));
        foreach (['5000', '0', '4000'] as $amount) {
            $result = $this->call('PUT', $path, [...$body, 'securityPayment' => $amount]);
            self::assertResponseIsSuccessful();
            self::assertEquals(5000, $result['securityBalance']['charged']);
            self::assertSame(0, $command->execute([]));
            self::assertEquals(5000, $this->call('GET', $path)['securityBalance']['charged']);
            self::assertFalse($result['securityBalance']['missing']);
            self::assertSame(1, $this->call('GET', $path.'/accruals?accrualType=securityDeposit')['total']);
        }
    }

    public function testAdminCanCorrectPaidDecemberAndAmendCurrentRentWithoutLosingOverrides(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'monthlyPayment' => '55000'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $path = '/api/contracts/'.$signed['id'];
        $admin = $this->token('ROLE_ADMIN');
        $read = fn (): array => array_column($this->call('GET', $path.'/accruals', token: $admin)['items'], null, 'periodMonth');
        $rows = $read();
        $december = $path.'/accruals/'.$rows['2026-12-01']['id'];
        $february = $path.'/accruals/'.$rows['2027-02-01']['id'];
        foreach ([$december, $february] as $url) {
            $this->call('POST', $url.'/payments', ['full' => true], $admin);
            self::assertResponseStatusCodeSame(201);
        }
        $amend = ['renterId' => $body['renterId'], 'monthlyPayment' => '110000', 'expiryDate' => $body['expiryDate']];
        $this->call('PUT', $path.'/amendment', $amend);
        self::assertResponseIsSuccessful();
        $rows = $read();
        self::assertSame(['110000.00', '55000.00', '55000.00'], array_column($rows, 'amount'));
        self::assertEquals(55000, $rows['2027-02-01']['remainingAmount']);
        self::assertTrue($rows['2026-12-01']['canEditAmount']);
        $input = ['type' => 'manual', 'expectedAmount' => '55000', 'amount' => '110000'];
        foreach (['ROLE_LAWYER', 'ROLE_DIRECTOR', 'ROLE_ACCOUNTANT'] as $role) {
            $this->call('POST', $december.'/corrections', $input, $this->token($role));
            self::assertResponseStatusCodeSame(403);
        }
        $this->call('POST', $december.'/corrections', [...$input, 'amount' => '-1'], $admin);
        self::assertResponseStatusCodeSame(422);
        $this->call('POST', $december.'/corrections', $input, $admin);
        self::assertResponseStatusCodeSame(204);
        $this->call('POST', $december.'/corrections', $input, $admin);
        self::assertResponseStatusCodeSame(409);
        $this->call('POST', $february.'/corrections', [...$input, 'amount' => '0', 'expectedAmount' => '110000'], $admin);
        self::assertResponseStatusCodeSame(204);
        $this->call('PUT', $path.'/amendment', [...$amend, 'monthlyPayment' => '120000']);
        self::assertResponseIsSuccessful();
        $rows = $read();
        self::assertEquals(0, $rows['2027-02-01']['amount']);
        self::assertEquals(55000, $rows['2026-12-01']['remainingAmount']);
        self::assertEquals(55000, $rows['2026-12-01']['payment']['amount']);
        self::assertNull($rows['2026-12-01']['discount']);
        self::assertSame('manual', $rows['2026-12-01']['adjustment']);
        self::assertNull($rows['2026-12-01']['fullAccrual']);
        $actions = array_column($this->call('GET', $path.'/history')['items'], 'type');
        self::assertSame(2, array_count_values($actions)['accrual_corrected']);
    }

    public function testChangingContractTermsRecalculatesCurrentAndFutureOrdinaryRent(): void
    {
        $body = [...$this->body(),
            'isSigned' => true,
            'contractDate' => '2027-01-15',
            'expiryDate' => '2027-06-30',
            'hasHoliday' => true,
            'holidayUntil' => '2027-01-31',
            'utilityPayment' => 'variable',
            'securityPayment' => '25000',
        ];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseStatusCodeSame(201);
        $contract = '/api/contracts/'.$signed['id'];
        $path = $contract.'/accruals';
        $director = $this->token('ROLE_DIRECTOR');
        foreach (['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01'] as $period) {
            $this->call('POST', $path, ['periodMonth' => $period], $director);
            self::assertResponseStatusCodeSame(201);
        }
        $rents = fn (array $list): array => array_column(array_filter(
            $list['items'],
            static fn (array $row): bool => !$row['isSecurityDeposit'] && null === $row['utility'],
        ), null, 'periodMonth');
        $before = $rents($this->call('GET', $path));
        $march = $path.'/'.$before['2027-03-01']['id'];
        $may = $path.'/'.$before['2027-05-01']['id'];
        $this->call('POST', $march.'/corrections', ['type' => 'discount', 'amount' => '9000', 'expectedAmount' => '10000'], $director);
        self::assertResponseStatusCodeSame(204);
        $this->call('POST', $may.'/payments', ['amount' => '1000', 'paymentDate' => '2027-02-10'], $director);
        self::assertResponseStatusCodeSame(201);
        $this->call('PUT', $contract.'/amendment', ['renterId' => $body['renterId'], 'monthlyPayment' => '18000', 'expiryDate' => '2027-05-15']);
        self::assertResponseStatusCodeSame(200);

        $after = $rents($this->call('GET', $path));
        self::assertSame(['0.00', '8709.68', '18000.00', '9000', '18000.00', '10000.00'], array_column($after, 'amount'));
        self::assertEquals(10, $after['2027-03-01']['discount']['percent']);
        self::assertEquals(1000, $after['2027-05-01']['payment']['amount']);
        self::assertEquals(7709.68, $after['2027-05-01']['remainingAmount']);

        $this->call('PUT', $contract.'/annulment', ['annulmentDate' => '2027-04-15']);
        self::assertResponseStatusCodeSame(200);
        $afterAnnulment = $rents($this->call('GET', $path));
        self::assertSame('9000.00', $afterAnnulment['2027-04-01']['amount']);
        self::assertSame('0.00', $afterAnnulment['2027-05-01']['amount']);
        self::assertEquals(0, $afterAnnulment['2027-05-01']['payment']['amount']);
        self::assertEquals(1000, $afterAnnulment['2027-05-01']['payments'][0]['amount']);
        if (static::getContainer()->get(ContractPaymentService::class)->isWalletAvailable()) {
            self::assertEquals(0, $this->call('GET', $path)['walletBalance']);
            self::assertEquals(9000, $afterAnnulment['2027-02-01']['remainingAmount']);
            self::assertTrue($afterAnnulment['2027-02-01']['payments'][0]['isWalletCredit']);
        } else {
            self::assertEquals(1000, $this->call('GET', $path)['walletBalance']);
        }
        $recalculations = array_filter($this->call('GET', $contract.'/history')['items'], static fn (array $row): bool => 'accrual_recalculated' === $row['type']);
        self::assertCount(6, $recalculations);
    }

    public function testNotAccruedUtilityPaymentSkipsUtilitiesOnSigningAndManualAccrual(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'contractDate' => '2027-01-01', 'utilityPayment' => 'not_accrued'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        self::assertResponseIsSuccessful();
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseStatusCodeSame(201);
        $path = '/api/contracts/'.$signed['id'];
        self::assertSame('not_accrued', $this->call('GET', $path)['utilityPayment']);
        self::assertSame(['rent', 'rent'], array_column($this->call('GET', $path.'/accruals')['items'], 'accrualType'));

        $accountant = $this->token('ROLE_ACCOUNTANT');
        $reportPath = '/api/accruals/report?objectId='.$body['objectId'];
        $report = $this->call('GET', $reportPath, token: $accountant);
        self::assertResponseIsSuccessful();
        self::assertFalse($report['items'][0]['utilityRequired']);
        self::assertSame([], $this->call('GET', $reportPath.'&accrualType=utility', token: $accountant)['items']);

        $this->call('POST', $path.'/accruals', ['periodMonth' => '2027-03-01'], $accountant);
        self::assertResponseStatusCodeSame(201);
        $march = $this->call('GET', $path.'/accruals?periodMonth=2027-03-01');
        self::assertSame(['rent'], array_column($march['items'], 'accrualType'));
    }

    public function testUtilityAccrualsHaveTheirOwnStatusesAndKeepExistingMonthsAfterContractChanges(): void
    {
        $body = $this->body();
        unset($body['utilityPayment']);
        $body = [...$body, 'isSigned' => true, 'contractDate' => '2027-01-01'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $signed = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('variable', $signed['utilityPayment']);
        $contract = '/api/contracts/'.$signed['id'];
        $items = $this->call('GET', $contract.'/accruals')['items'];
        $utilities = array_values(array_filter($items, static fn (array $row): bool => null !== $row['utility']));
        self::assertSame(['2027-02-01', '2027-01-01'], array_column($utilities, 'periodMonth'));
        self::assertSame([null, null], array_column($utilities, 'amount'));
        self::assertSame(['utility', 'utility'], array_column($utilities, 'accrualType'));
        $sorted = $this->call('GET', $contract.'/accruals?sort=remainingAmount')['items'];
        self::assertSame(array_column($utilities, 'id'), array_column(array_slice($sorted, -2), 'id'));

        $januaryRows = $this->call('GET', $contract.'/accruals?periodMonth=2027-01-01');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $januaryRows['total']);
        self::assertSame(['2027-01-01', '2027-01-01'], array_column($januaryRows['items'], 'periodMonth'));
        self::assertSame(['2027-02-01', '2027-01-01'], $januaryRows['accruedPeriods']);
        $cardUtilities = $this->call('GET', $contract.'/accruals?accrualType=utility');
        self::assertSame(array_column($utilities, 'id'), array_column($cardUtilities['items'], 'id'));
        $januaryUtility = $this->call('GET', $contract.'/accruals?periodMonth=2027-01-01&accrualType=utility');
        self::assertSame(1, $januaryUtility['total']);
        self::assertSame([$utilities[1]['id']], array_column($januaryUtility['items'], 'id'));
        $cardByPeriod = $this->call('GET', $contract.'/accruals?sort=periodMonth');
        self::assertSame(['2027-01-01', '2027-01-01', '2027-02-01', '2027-02-01'], array_column($cardByPeriod['items'], 'periodMonth'));

        $registry = '?objectId='.$body['objectId'].'&unpaidOnly=0';
        $currentUtility = $this->call('GET', '/api/accruals'.$registry.'&accrualType=utility');
        self::assertSame([$utilities[0]['id']], array_column($currentUtility['items'], 'id'));
        $allUtility = $this->call('GET', '/api/accruals'.$registry.'&accrualType=utility&allPeriods=1');
        self::assertSame(array_column($utilities, 'id'), array_column($allUtility['items'], 'id'));
        $allRent = $this->call('GET', '/api/accruals'.$registry.'&accrualType=rent&allPeriods=1');
        self::assertSame(['rent', 'rent'], array_column($allRent['items'], 'accrualType'));
        $byType = $this->call('GET', '/api/accruals'.$registry.'&allPeriods=1&sort=accrualType');
        self::assertSame(['rent', 'rent', 'utility', 'utility'], array_column($byType['items'], 'accrualType'));

        $this->client->request('GET', '/api/accruals/export'.$registry.'&accrualType=utility&allPeriods=1&columns=accrualType,periodMonth,remainingAmount&page=2', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        self::assertResponseIsSuccessful();
        $file = tempnam(sys_get_temp_dir(), 'test-accruals-xlsx-');
        try {
            file_put_contents($file, $this->client->getInternalResponse()->getContent());
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($file));
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $styles = $zip->getFromName('xl/styles.xml');
            $zip->close();
            self::assertStringContainsString('>Тип начисления<', $sheet);
            self::assertSame(2, substr_count($sheet, '>Коммуналка<'));
            self::assertStringContainsString('>Долг, руб<', $sheet);
            self::assertSame(2, substr_count($sheet, '>Нет<'));
            self::assertStringContainsString('>Период<', $sheet);
            self::assertMatchesRegularExpression('/<c r="B[23]" s="\d+" t="n"><v>46388<\/v><\/c>/', $sheet);
            self::assertMatchesRegularExpression('/<c r="B[23]" s="\d+" t="n"><v>46419<\/v><\/c>/', $sheet);
            self::assertStringContainsString('[$-419]mmmm', $styles);
            self::assertStringNotContainsString('>Назначение<', $sheet);
            self::assertStringNotContainsString('>Начислено, руб<', $sheet);
        } finally {
            unlink($file);
        }

        $updated = $this->call('PUT', $contract, [...$body, 'utilityPayment' => 'independent']);
        self::assertResponseIsSuccessful();
        self::assertSame('independent', $updated['utilityPayment']);
        self::assertSame($items, $this->call('GET', $contract.'/accruals')['items']);

        $accountant = $this->token('ROLE_ACCOUNTANT');
        $director = $this->token('ROLE_DIRECTOR');
        $path = $contract.'/accruals/'.$utilities[0]['id'];
        $this->call('PUT', $path.'/utility/paid');
        self::assertResponseStatusCodeSame(403);
        $this->call('PUT', $path.'/utility/cancelled', token: $accountant);
        self::assertResponseStatusCodeSame(403);
        $this->call('PUT', $path.'/utility/partial', token: $accountant);
        self::assertResponseStatusCodeSame(204);
        $query = '/api/accruals?periodMonth=2027-02-01&unpaidOnly=1&objectId='.$body['objectId'];
        $utilityInRegistry = fn (): array => array_values(array_filter($this->call('GET', $query)['items'], static fn (array $row): bool => null !== $row['utility']));
        self::assertSame('partial', $utilityInRegistry()[0]['utility']['status']);
        $this->call('PUT', $path.'/utility/cancelled', token: $director);
        self::assertResponseStatusCodeSame(409);
        $this->call('PUT', $path.'/utility/paid', token: $director);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $utilityInRegistry());

        $january = $contract.'/accruals/'.$utilities[1]['id'];
        $this->call('PUT', $january.'/utility/cancelled', token: $director);
        self::assertResponseStatusCodeSame(204);
        $this->call('PUT', $january.'/utility/paid', token: $director);
        self::assertResponseStatusCodeSame(409);
        self::assertContains('utility_accrual_cancelled', array_column($this->call('GET', $contract.'/history')['items'], 'type'));
    }

    public function testSigningPreviewDividesOnePaymentAcrossCalendarHolidayMonths(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'contractDate' => '2027-01-15', 'monthlyPayment' => '90000', 'hasHoliday' => true, 'holidayUntil' => '2027-03-10'];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        self::assertResponseIsSuccessful();
        self::assertSame(['2027-01-01', '2027-02-01', '2027-03-01'], array_column($preview['periods'], 'periodMonth'));
        self::assertSame(['30000.00', '30000.00', '30000.00'], array_column($preview['periods'], 'amount'));
        self::assertSame([true, true, true], array_column($preview['periods'], 'isHoliday'));

        $this->clock->modify('2027-04-07 12:00:00 +03:00');
        $preview = $this->call('POST', '/api/contracts/signing-preview', [...$body, 'monthlyPayment' => '100.01']);
        self::assertSame(['33.34', '33.34', '33.33', '100.01'], array_column($preview['periods'], 'amount'));
        self::assertSame([true, true, true, false], array_column($preview['periods'], 'isHoliday'));

        $this->call('POST', '/api/contracts/signing-preview', [...$body, 'holidayUntil' => '2027-05-01']);
        self::assertResponseStatusCodeSame(422);
        $this->call('POST', '/api/contracts/signing-preview', [...$body, 'holidayUntil' => null]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testDraftHolidayScheduleIsSavedOnceAndLawyerCanCorrectThroughTheEndDate(): void
    {
        $body = [...$this->body(), 'contractDate' => '2027-01-15', 'monthlyPayment' => '90000', 'hasHoliday' => true, 'holidayUntil' => '2027-03-10'];
        $draft = $this->call('POST', '/api/contracts', $body);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([false, true, '2027-03-10'], [$draft['isSigned'], $draft['hasHoliday'], $draft['holidayUntil']]);
        $path = '/api/contracts/'.$draft['id'];
        $read = fn (): array => $this->call('GET', $path.'/accruals')['items'];
        $items = $read();
        $schedule = array_column($items, 'id');
        self::assertSame(['2027-03-01', '2027-02-01', '2027-01-01'], array_column($items, 'periodMonth'));
        self::assertSame(['30000.00', '30000.00', '30000.00'], array_column($items, 'amount'));
        self::assertSame([true, true, true], array_column($items, 'canCorrect'));
        self::assertSame(0, $this->call('GET', '/api/accruals?activeOnly=0&unpaidOnly=0&objectId='.$body['objectId'])['total']);
        self::assertSame(0, $this->call('GET', '/api/accruals?debtOnly=1&objectId='.$body['objectId'])['total']);

        $this->call('PUT', $path, [...$body, 'holidayUntil' => '2027-02-28']);
        self::assertResponseStatusCodeSame(422);
        $updated = [...$body, 'monthlyPayment' => '120000'];
        $this->call('PUT', $path, $updated);
        self::assertResponseIsSuccessful();
        self::assertSame(['30000.00', '30000.00', '30000.00'], array_column($read(), 'amount'));

        $this->clock->modify('2027-03-10 23:59:59 +03:00');
        $corrections = $path.'/accruals/'.$schedule[0].'/corrections';
        $discount = ['type' => 'discount', 'amount' => '28000.00', 'expectedAmount' => '30000.00'];
        $this->call('POST', $corrections, $discount);
        self::assertResponseStatusCodeSame(204);
        $restoration = $read()[0]['fullAccrual'];
        self::assertSame('30000.00', $restoration['amount']);
        $restore = ['type' => 'restore', 'amount' => $restoration['amount'], 'expectedAmount' => '28000.00', 'expectedCorrectionId' => $restoration['correctionId']];
        $this->clock->sleep(1);
        self::assertFalse($read()[0]['canCorrect']);
        $this->call('POST', $corrections, $restore);
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', $corrections, $restore, $this->token('ROLE_DIRECTOR'));
        self::assertResponseStatusCodeSame(204);

        $signed = [...$updated, 'isSigned' => true];
        $preview = $this->call('POST', $path.'/signing-preview', $signed);
        self::assertSame([], $preview['periods']);
        $this->call('PUT', $path, $signed);
        self::assertResponseIsSuccessful();
        self::assertSame($schedule, array_column($read(), 'id'));
        self::assertSame(1, $this->call('GET', '/api/accruals?debtOnly=1&objectId='.$body['objectId'])['total']);
    }

    public function testLateSigningRequiresConfirmationAndPostsAllRentalMonthsExactlyOnce(): void
    {
        $body = $this->body();
        $contract = $this->call('POST', '/api/contracts', $body);
        $sign = [...$body, 'square' => null, 'isSigned' => true];
        $preview = $this->call('POST', '/api/contracts/'.$contract['id'].'/signing-preview', $sign);
        $before = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM contract_accruals');
        $error = $this->call('PUT', '/api/contracts/'.$contract['id'], $sign);
        $status = $this->client->getResponse()->getStatusCode();
        $stillUnsigned = $this->em->getConnection()->fetchOne('SELECT is_signed FROM contracts WHERE id = ?', [$contract['id']]);
        $signed = $this->call('PUT', '/api/contracts/'.$contract['id'], [...$sign, 'signingConfirmation' => $preview['confirmation'] ?? '']);
        $this->call('PUT', '/api/contracts/'.$contract['id'], [...$sign, 'signingConfirmation' => $preview['confirmation'] ?? '']);
        $repeatStatus = $this->client->getResponse()->getStatusCode();
        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT period_month, amount FROM contract_accruals ORDER BY period_month');

        self::assertSame(
            [3, '30000.00', 0, 422, true, false, true, 409, [['period_month' => '2026-12-01', 'amount' => '10000.00'], ['period_month' => '2027-01-01', 'amount' => '10000.00'], ['period_month' => '2027-02-01', 'amount' => '10000.00']]],
            [$preview['monthCount'] ?? null, $preview['totalAmount'] ?? null, $before, $status, isset($error['errors']['signingConfirmation']), $stillUnsigned, $signed['isSigned'] ?? null, $repeatStatus, $rows],
        );
    }

    public function testChangedAmountInvalidatesConfirmationWithoutSigningOrAccruing(): void
    {
        $body = [...$this->body(), 'isSigned' => true];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $error = $this->call('POST', '/api/contracts', [...$body, 'monthlyPayment' => '20000', 'signingConfirmation' => $preview['confirmation'] ?? '']);

        self::assertSame([422, true, 0, 0], [$this->client->getResponse()->getStatusCode(), isset($error['errors']['signingConfirmation']), (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM contracts'), (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM contract_accruals')]);
    }

    public function testPreviewProratesInclusiveRentalDaysAndClampsAccountingStart(): void
    {
        $body = [...$this->body(), 'isSigned' => true, 'contractDate' => '2026-12-16', 'expiryDate' => '2027-01-15', 'monthlyPayment' => '3100'];
        $partial = $this->call('POST', '/api/contracts/signing-preview', $body);
        $rounded = $this->call('POST', '/api/contracts/signing-preview', [...$body, 'contractDate' => '2026-01-01', 'expiryDate' => '2027-01-31', 'monthlyPayment' => '100.005']);
        $future = $this->call('POST', '/api/contracts/signing-preview', [...$body, 'contractDate' => '2027-03-15', 'expiryDate' => '2027-04-30']);

        self::assertSame([2, '3100.00', ['1600.00', '1500.00'], 2, '200.02', 0, '0.00'], [$partial['monthCount'] ?? null, $partial['totalAmount'] ?? null, array_column($partial['periods'] ?? [], 'amount'), $rounded['monthCount'] ?? null, $rounded['totalAmount'] ?? null, $future['monthCount'] ?? null, $future['totalAmount'] ?? null]);
    }

    public function testAccrualListShowsNewestMonthsAndUsesLatestCorrection(): void
    {
        $body = $this->body();
        $draft = $this->call('POST', '/api/contracts', $body);
        $draftList = $this->call('GET', '/api/contracts/'.$draft['id'].'/accruals');
        self::assertResponseIsSuccessful();
        self::assertSame([
            'items' => [],
            'accruedPeriods' => [],
            'canChargeDeposit' => false,
            'canAddAccrual' => false,
            'nextAccrualPeriod' => null,
            'availableAccrualPeriods' => [],
            'canRecordPayment' => false,
            'canCorrect' => false,
            'securityBalance' => null,
            'walletBalance' => '0',
            'total' => 0,
            'page' => 1,
            'pageSize' => 20,
        ], $draftList);

        $sign = [...$body, 'square' => null, 'isSigned' => true];
        $path = '/api/contracts/'.$draft['id'];
        $preview = $this->call('POST', $path.'/signing-preview', $sign);
        $this->call('PUT', $path, [...$sign, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseIsSuccessful();

        $connection = $this->em->getConnection();
        $authorId = $this->call('GET', '/api/auth/me')['id'];
        $correction = [
            'contract_accrual_id' => $connection->fetchOne(
                'SELECT id FROM contract_accruals WHERE contract_id = ? AND period_month = ?',
                [$draft['id'], '2027-01-01'],
            ),
            'period_start' => '2027-01-01',
            'period_end' => '2027-01-31',
            'monthly_payment' => '10000',
            'created_by_id' => $authorId,
            'created_at' => '2027-02-10 12:00:00',
        ];
        $connection->insert('contract_accruals_correction', [...$correction, 'amount' => '5000.00']);
        $connection->insert('contract_accruals_correction', [...$correction, 'amount' => '0.00']);
        $connection->insert('contract_payments', [
            'contract_id' => $draft['id'],
            'created_by_id' => $authorId,
            'payment_date' => '2027-02-01',
            'amount' => '10000.00',
        ]);

        $result = $this->call('GET', $path.'/accruals');

        self::assertResponseIsSuccessful();
        self::assertSame(3, $result['total']);
        self::assertSame(['2027-02-01', '2027-01-01', '2026-12-01'], array_column($result['items'], 'periodMonth'));
        self::assertSame(['10000.00', '0.00', '10000.00'], array_column($result['items'], 'amount'));
        self::assertSame([null, null, null], array_column($result['items'], 'payment'));
    }

    private function accrualPaths(array $overrides = []): array
    {
        $body = [...$this->body(), 'isSigned' => true, ...$overrides];
        $preview = $this->call('POST', '/api/contracts/signing-preview', $body);
        $contract = $this->call('POST', '/api/contracts', [...$body, 'signingConfirmation' => $preview['confirmation']]);
        $listPath = '/api/contracts/'.$contract['id'].'/accruals';
        $row = $this->call('GET', $listPath)['items'][0];

        return [$listPath, $listPath.'/'.$row['id']];
    }

    public function testRegistryFiltersAndOrdersByTheEffectiveDifference(): void
    {
        [$firstPath, $firstRow] = $this->accrualPaths(['contractNum' => 'REG-1', 'monthlyPayment' => '20000']);
        $second = $this->body();
        $draft = $this->call('POST', '/api/contracts', [...$second, 'contractNum' => 'REG-2']);
        $sign = [...$second, 'square' => null, 'contractNum' => 'REG-2', 'isSigned' => true];
        $contractPath = '/api/contracts/'.$draft['id'];
        $preview = $this->call('POST', $contractPath.'/signing-preview', $sign);
        $this->call('PUT', $contractPath, [...$sign, 'signingConfirmation' => $preview['confirmation']]);
        [$expiredPath] = $this->accrualPaths(['contractNum' => 'REG-3', 'expiryDate' => '2027-02-06', 'monthlyPayment' => '100000']);

        $director = $this->token('ROLE_DIRECTOR');
        $correct = fn (string $amount, string $expected): array => $this->call('POST', $firstRow.'/corrections', [
            'type' => 'discount', 'amount' => $amount, 'expectedAmount' => $expected,
        ], $director);
        $correct('18000.00', '20000.00');
        self::assertResponseStatusCodeSame(204);
        $correct('9000.00', '18000.00');
        self::assertResponseStatusCodeSame(204);

        $initial = $this->call('GET', '/api/accruals');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $initial['total']);
        self::assertSame(['REG-2', 'REG-1'], array_column(array_column($initial['items'], 'contract'), 'contractNum'));
        $discount = $initial['items'][1]['discount'];
        self::assertSame(['amount' => '9000.00', 'percent' => '50.000000'], $discount);
        self::assertSame($discount, $this->call('GET', $firstPath)['items'][0]['discount']);

        $filterByObject = $this->call('GET', '/api/accruals?objectId='.$second['objectId']);
        self::assertSame(1, $filterByObject['total']);
        self::assertSame(['Accrual object', 'Accrual renter', $draft['id']], [
            $filterByObject['items'][0]['objectName'], $filterByObject['items'][0]['renterName'], $filterByObject['items'][0]['contract']['id'],
        ]);
        $previous = $this->call('GET', '/api/accruals?periodMonth=2027-01-01&activeOnly=0&renterId='.$second['renterId']);
        self::assertSame(['2027-01-01'], array_column($previous['items'], 'periodMonth'));
        $allContracts = $this->call('GET', '/api/accruals?activeOnly=0');
        self::assertSame($this->call('GET', $expiredPath)['items'][0]['id'], $allContracts['items'][0]['id']);

        $this->clock->modify('2027-02-04 23:59:59 +03:00');
        self::assertSame(3, $this->call('GET', '/api/accruals')['total']);
        self::assertSame(0, $this->call('GET', '/api/accruals?debtOnly=1')['total']);
        self::assertSame(3, $this->call('GET', '/api/accruals?debtOnly=1&unpaidOnly=1')['total']);
        $this->call('POST', $firstRow.'/corrections', ['type' => 'discount', 'amount' => '0', 'expectedAmount' => '9000.00'], $director);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(2, $this->call('GET', '/api/accruals?unpaidOnly=1')['total']);
        self::assertSame(3, $this->call('GET', '/api/accruals?unpaidOnly=0')['total']);
        $this->clock->sleep(1);
        self::assertSame(2, $this->call('GET', '/api/accruals?debtOnly=1')['total']);
    }

    public function testAccrualHistoryCapturesActorsAndPeriods(): void
    {
        $events = [];
        static::getContainer()->get('event_dispatcher')->addListener(ContractHistoryEvent::class, static function (ContractHistoryEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $creator = $this->call('GET', '/api/auth/me');
        [$listPath, $rowPath] = $this->accrualPaths();
        $contractPath = substr($listPath, 0, -strlen('/accruals'));
        $director = $this->token('ROLE_DIRECTOR');
        $directorId = $this->call('GET', '/api/auth/me', token: $director)['id'];
        $correct = fn (string $type, string $amount, string $expected, ?int $id = null): array => $this->call(
            'POST',
            $rowPath.'/corrections',
            ['type' => $type, 'amount' => $amount, 'expectedAmount' => $expected, 'expectedCorrectionId' => $id],
            $director,
        );
        $correct('discount', '7500.00', '10000.00');
        self::assertResponseStatusCodeSame(204);
        $preview = $this->call('GET', $listPath, token: $director)['items'][0]['fullAccrual'];
        $correct('restore', $preview['amount'], '7500.00', $preview['correctionId']);
        self::assertResponseStatusCodeSame(204);

        self::assertSame([
            ContractHistoryAction::ContractVersion,
            ContractHistoryAction::AccrualCreated,
            ContractHistoryAction::AccrualCreated,
            ContractHistoryAction::AccrualCreated,
            ContractHistoryAction::DiscountApplied,
            ContractHistoryAction::AccrualRestored,
        ], array_column($events, 'action'));
        self::assertSame([
            $creator['id'], $creator['id'], $creator['id'], $creator['id'], $directorId, $directorId,
        ], array_column($events, 'actorId'));
        self::assertSame([null, '2026-12-01', '2027-01-01', '2027-02-01', '2027-02-01', '2027-02-01'], array_column($events, 'periodMonth'));

        if (!static::getContainer()->get(\App\Service\ContractHistoryLog::class)->isAvailable()) {
            return;
        }
        $accountant = $this->token('ROLE_ACCOUNTANT');
        $accountantId = $this->call('GET', '/api/auth/me', token: $accountant)['id'];
        $this->call('POST', $rowPath.'/payments', ['amount' => '1000.00', 'paymentDate' => '2027-02-08'], $accountant);
        self::assertResponseStatusCodeSame(201);
        $paymentId = $this->call('GET', $listPath, token: $director)['items'][0]['deletablePayments'][0]['id'];
        $fullPayment = $this->call('POST', $rowPath.'/payments', ['full' => true], $accountant);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('9000.00', $fullPayment['amount']);
        $this->call('DELETE', $rowPath.'/payments/'.$paymentId, token: $director);
        self::assertResponseStatusCodeSame(204);
        $history = $this->call('GET', $contractPath.'/history');
        self::assertSame([
            'payment_cancelled', 'payment_recorded', 'payment_recorded', 'accrual_restored', 'discount_applied',
            'accrual_created', 'accrual_created', 'accrual_created', 'created',
        ], array_column($history['items'], 'type'));
        self::assertSame(
            [$directorId, $accountantId, $accountantId, $directorId, $directorId, $creator['id'], $creator['id'], $creator['id'], $creator['id']],
            array_column(array_column($history['items'], 'actor'), 'id')
        );
        self::assertSame('2027-02-08', $history['items'][0]['details']['paymentDate']);
        self::assertSame(['100', '10.000000', '25.000000'], array_map(
            static fn (int $index): string => $history['items'][$index]['details']['percentage'],
            [1, 2, 4],
        ));
    }

    public function testOnlyDirectorCanCorrectAccrualAndTheLastAdjustmentUsesTheConfirmedAmount(): void
    {
        [$listPath, $rowPath] = $this->accrualPaths();
        $accountant = $this->token('ROLE_ACCOUNTANT');
        $director = $this->token('ROLE_DIRECTOR');
        $discount = ['type' => 'discount', 'amount' => '8125.50', 'expectedAmount' => '10000'];
        $holiday = ['type' => 'holiday', 'amount' => '0', 'expectedAmount' => '8125.50'];

        $this->call('POST', $rowPath.'/payments', ['full' => true]);
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', $rowPath.'/corrections', $discount, $accountant);
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', $rowPath.'/corrections', [...$discount, 'amount' => '10000.01'], $director);
        self::assertResponseStatusCodeSame(422);
        $this->call('POST', $rowPath.'/corrections', $discount, $director);
        self::assertResponseStatusCodeSame(204);
        $this->call('POST', $rowPath.'/corrections', $discount, $director);
        self::assertResponseStatusCodeSame(409);

        $state = $this->call('GET', $listPath, token: $director);
        self::assertTrue($state['canCorrect']);
        self::assertSame('8125.50', $state['items'][0]['amount']);

        $this->call('POST', $rowPath.'/corrections', $holiday, $director);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('8125.50', $this->call('GET', $listPath)['items'][0]['amount']);

        $this->call('POST', $rowPath.'/corrections', [...$holiday, 'type' => 'discount'], $director);
        self::assertResponseStatusCodeSame(204);
        $state = $this->call('GET', $listPath);
        self::assertSame('0', $state['items'][0]['amount']);
        self::assertSame('10000.00', $this->em->getConnection()->fetchOne(
            'SELECT amount FROM contract_accruals WHERE id = ?',
            [$state['items'][0]['id']],
        ));
        self::assertSame(['Скидка', 'Скидка'], $this->em->getConnection()->fetchFirstColumn(
            'SELECT comment FROM contract_accruals_correction WHERE contract_accrual_id = ? ORDER BY id',
            [$state['items'][0]['id']],
        ));
    }

    public function testRestoresTheRateAtMoscowMonthStartForDirectorAndAdmins(): void
    {
        [$listPath] = $this->accrualPaths();
        $director = $this->token('ROLE_DIRECTOR');
        $admin = $this->token('ROLE_ADMIN');
        $superAdmin = $this->token('ROLE_SUPER_ADMIN');
        $month = '2026-12-01';
        $row = array_column($this->call('GET', $listPath)['items'], null, 'periodMonth')[$month];
        $rowPath = $listPath.'/'.$row['id'].'/corrections';

        $connection = $this->em->getConnection();
        $archive = <<<'SQL'
            INSERT INTO contracts_history
            SELECT (jsonb_populate_record(NULL::contracts_history,
                to_jsonb(c) || jsonb_build_object('monthly_payment', ?::numeric,
                    'valid_from', ?::timestamp, 'valid_to', ?::timestamp))).*
            FROM contracts c JOIN contract_accruals a ON a.contract_id = c.id
            WHERE a.id = ?
            SQL;
        $connection->executeStatement($archive, ['14000', '2026-11-01', '2026-11-30 21:00:00', $row['id']]);
        $connection->executeStatement($archive, ['12500', '2026-11-30 21:00:00', '2026-11-30 22:00:00', $row['id']]);

        $discount = ['type' => 'discount', 'amount' => '8000', 'expectedAmount' => '10000'];
        $this->call('POST', $rowPath, $discount, $director);
        self::assertResponseStatusCodeSame(204);
        $view = array_column($this->call('GET', $listPath, token: $director)['items'], null, 'periodMonth')[$month];
        self::assertSame('discount', $view['adjustment']);
        self::assertSame('12500.00', $view['fullAccrual']['amount']);
        $adminView = array_column($this->call('GET', $listPath, token: $admin)['items'], null, 'periodMonth')[$month];
        self::assertSame('discount', $adminView['adjustment']);
        self::assertSame($view['fullAccrual'], $adminView['fullAccrual']);
        $superAdminView = array_column($this->call('GET', $listPath, token: $superAdmin)['items'], null, 'periodMonth')[$month];
        self::assertSame($view['fullAccrual'], $superAdminView['fullAccrual']);

        $restore = [
            'type' => 'restore',
            'amount' => '12500.00',
            'expectedAmount' => '8000',
            'expectedCorrectionId' => $view['fullAccrual']['correctionId'],
        ];
        $this->call('POST', $rowPath, $restore, $this->token('ROLE_ACCOUNTANT'));
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', $rowPath, [...$restore, 'expectedCorrectionId' => $restore['expectedCorrectionId'] + 1], $director);
        self::assertResponseStatusCodeSame(409);
        $this->call('POST', $rowPath, [...$restore, 'amount' => '10000.00'], $director);
        self::assertResponseStatusCodeSame(409);
        $this->call('POST', $rowPath, $restore, $superAdmin);
        self::assertResponseStatusCodeSame(204);
        $view = array_column($this->call('GET', $listPath, token: $director)['items'], null, 'periodMonth')[$month];
        self::assertSame(['12500.00', null, null], [$view['amount'], $view['adjustment'], $view['fullAccrual']]);
        self::assertSame(['Скидка', 'Полное начисление'], $connection->fetchFirstColumn(
            'SELECT comment FROM contract_accruals_correction WHERE contract_accrual_id = ? ORDER BY id',
            [$row['id']],
        ));
    }

    public function testRestoresLegacyHolidayUsingOriginalProrationWhenNoSignedVersionExistedAtMonthStart(): void
    {
        [$listPath] = $this->accrualPaths(['contractDate' => '2026-12-16', 'monthlyPayment' => '3100']);
        $director = $this->token('ROLE_DIRECTOR');
        $month = '2026-12-01';
        $row = array_column($this->call('GET', $listPath)['items'], null, 'periodMonth')[$month];
        $rowPath = $listPath.'/'.$row['id'].'/corrections';
        self::assertSame('1600.00', $row['amount']);

        $directorId = $this->call('GET', '/api/auth/me', token: $director)['id'];
        $this->em->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO contract_accruals_correction (contract_accrual_id, period_start, period_end, monthly_payment, amount, created_by_id, comment)
                SELECT id, period_start, period_end, monthly_payment, 0, ?, ? FROM contract_accruals WHERE id = ?
                SQL,
            [$directorId, 'Каникулы', $row['id']],
        );
        $view = array_column($this->call('GET', $listPath, token: $director)['items'], null, 'periodMonth')[$month];
        self::assertSame(['0', 'holiday', '1600.00'], [$view['amount'], $view['adjustment'], $view['fullAccrual']['amount']]);

        $this->call('POST', $rowPath, [
            'type' => 'restore',
            'amount' => $view['fullAccrual']['amount'],
            'expectedAmount' => '0',
            'expectedCorrectionId' => $view['fullAccrual']['correctionId'],
        ], $director);
        self::assertResponseStatusCodeSame(204);
        $view = array_column($this->call('GET', $listPath, token: $director)['items'], null, 'periodMonth')[$month];
        self::assertSame(['1600.00', null], [$view['amount'], $view['adjustment']]);
    }

    public function testPaymentDeletionPermissionUsesAuthorAndExactOneHourBoundary(): void
    {
        $accountantToken = $this->token('ROLE_ACCOUNTANT');
        $directorToken = $this->token('ROLE_DIRECTOR');
        $accountant = $this->em->find(User::class, $this->call('GET', '/api/auth/me', token: $accountantToken)['id']);
        $director = $this->em->find(User::class, $this->call('GET', '/api/auth/me', token: $directorToken)['id']);
        $payments = static::getContainer()->get(ContractPaymentService::class);
        $createdAt = new \DateTimeImmutable('2027-02-10 12:00:00');
        $payment = ['created_by_id' => $accountant->getId(), 'created_at' => $createdAt->format('Y-m-d H:i:s')];

        self::assertTrue($payments->canDelete($payment, $accountant, $createdAt));
        self::assertTrue($payments->canDelete($payment, $accountant, $createdAt->modify('+59 minutes 59 seconds')));
        self::assertFalse($payments->canDelete($payment, $accountant, $createdAt->modify('+1 hour')));
        self::assertFalse($payments->canDelete([...$payment, 'created_by_id' => -1], $accountant, $createdAt));
        self::assertTrue($payments->canDelete($payment, $director, $createdAt->modify('+1 day')));
    }

    public function testFullPaymentRecordsTheDatabaseRemainderOnTheCurrentMoscowDate(): void
    {
        $token = $this->token('ROLE_ACCOUNTANT');
        $actor = $this->em->find(User::class, $this->call('GET', '/api/auth/me', token: $token)['id']);
        $clock = new MockClock('2027-02-09 21:30:00 UTC');
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(3))->method('fetchOne')->willReturnCallback(
            static function (string $sql, array $parameters = []) use ($actor): bool|string|int {
                if (str_contains($sql, 'to_regclass')) {
                    return true;
                }
                if (str_contains($sql, 'GREATEST')) {
                    self::assertSame(['10000.00', 5], $parameters);

                    return '7499.50';
                }
                self::assertStringStartsWith('INSERT INTO contract_payments', $sql);
                self::assertSame([7, $actor->getId(), '2027-02-10', '7499.50'], array_slice($parameters, 0, 4));

                return 42;
            },
        );
        $connection->expects(self::once())->method('insert')->with('contract_payment_allocations', [
            'contract_payment_id' => 42,
            'contract_accrual_id' => 5,
            'amount' => '7499.50',
        ])->willReturn(1);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $events = new EventDispatcher();
        $recorded = [];
        $events->addListener(ContractHistoryEvent::class, static function (ContractHistoryEvent $event) use (&$recorded): void {
            $recorded[] = $event;
        });
        $payments = new ContractPaymentService($manager, $clock, $events);

        self::assertSame('7499.50', $payments->record(7, ['id' => 5, 'amount' => '10000.00', 'period_month' => '2027-02-01'], new ContractPaymentInput(full: true), $actor));
        self::assertEquals([new ContractHistoryEvent(7, ContractHistoryAction::PaymentRecorded, $actor->getId(), '2027-02-01', '7499.50', paymentDate: '2027-02-10')], $recorded);
    }

    public function testCancelsAllPaymentsOnlyWhenConfirmedSetAndRightsMatch(): void
    {
        if (!$this->em->getConnection()->fetchOne("SELECT to_regclass('contract_payment_allocations') IS NOT NULL")) {
            self::markTestSkipped('Apply Version20261202110000 to the test database first.');
        }

        [$listPath, $rowPath] = $this->accrualPaths();
        $director = $this->token('ROLE_DIRECTOR');
        $accountant = $this->token('ROLE_ACCOUNTANT');
        $read = fn (): array => $this->call('GET', $listPath, token: $director)['items'][0];
        $this->call('POST', $rowPath.'/payments', ['amount' => '2500.25', 'paymentDate' => '2027-02-01'], $accountant);
        self::assertResponseStatusCodeSame(201);
        $this->call('POST', $rowPath.'/payments', ['amount' => '1000.05', 'paymentDate' => '2027-02-02'], $director);
        self::assertResponseStatusCodeSame(201);
        $paymentIds = array_column($read()['payments'], 'id');

        $this->call('POST', $rowPath.'/payments/cancel', ['paymentIds' => [$paymentIds[0]]], $director);
        self::assertResponseStatusCodeSame(409);
        $this->call('POST', $rowPath.'/payments/cancel', ['paymentIds' => $paymentIds], $accountant);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($paymentIds, array_column($read()['payments'], 'id'));

        $this->call('POST', $rowPath.'/payments/cancel', ['paymentIds' => array_reverse($paymentIds)], $director);
        self::assertResponseStatusCodeSame(204);
        $updated = $read();
        self::assertSame([[], '10000.00'], [$updated['payments'], $updated['remainingAmount']]);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM contract_payments WHERE is_deleted AND id IN (?, ?)',
            $paymentIds,
        ));
        $this->call('POST', $rowPath.'/payments/cancel', ['paymentIds' => $paymentIds], $director);
        self::assertResponseStatusCodeSame(409);
    }

    public function testWalletRecognizesLegacyReceiptsAndExcludesCancelledPayments(): void
    {
        [$list, $row] = $this->accrualPaths();
        $director = $this->token('ROLE_DIRECTOR');
        $contract = dirname($list);
        $read = fn (): array => $this->call('GET', $list, token: $director);
        $this->call('POST', $row.'/payments', ['amount' => '8000', 'paymentDate' => '2027-02-01'], $director);
        $this->call('POST', $row.'/payments', ['amount' => '2000', 'paymentDate' => '2027-02-02'], $director);
        $receipts = $read()['items'][0]['payments'];
        // Reproduce a pre-wallet payment, including its full allocation to the source period.
        $db = $this->em->getConnection();
        $db->update('contract_payments', ['amount' => '3210.34'], ['id' => $receipts[1]['id']]);
        $db->update('contract_payment_allocations', ['amount' => '3210.34'], ['contract_payment_id' => $receipts[1]['id']]);
        self::assertSame('1210.34', $this->call('GET', $contract)['walletBalance']);
        self::assertSame('1210.34', $read()['walletBalance']);
        self::assertSame('3210.34', $read()['items'][0]['payments'][1]['amount']);
        self::assertEquals(2000, $read()['items'][0]['payments'][1]['appliedAmount']);
        self::assertEquals(10000, $read()['items'][0]['payment']['amount']);
        self::assertNull($read()['items'][1]['payment']);

        $this->call('POST', $row.'/corrections', ['type' => 'manual', 'expectedAmount' => '10000', 'amount' => '9000'], $this->token('ROLE_ADMIN'));
        self::assertResponseStatusCodeSame(204);
        if (static::getContainer()->get(ContractPaymentService::class)->isWalletAvailable()) {
            $state = $read();
            self::assertEquals(0, $state['walletBalance']);
            $oldest = $state['items'][2];
            self::assertSame('2026-12-01', $oldest['periodMonth']);
            self::assertEquals('2210.34', $oldest['payments'][0]['amount']);
            $this->call('DELETE', $row.'/payments/'.$receipts[1]['id'], token: $director);
            self::assertResponseStatusCodeSame(409);
            $this->call('DELETE', $list.'/'.$oldest['id'].'/payments/'.$oldest['payments'][0]['id'], token: $director);
            self::assertResponseStatusCodeSame(204);
        }
        self::assertSame('2210.34', $read()['walletBalance']);
        $this->call('DELETE', $row.'/payments/'.$receipts[1]['id'], token: $director);
        self::assertResponseStatusCodeSame(204);
        self::assertEquals(0, $read()['walletBalance']);
        self::assertEquals(1000, $read()['items'][0]['remainingAmount']);
    }

    public function testWalletRequiresRepeatedPaymentAmount(): void
    {
        [$list, $row] = $this->accrualPaths(['contractDate' => '2027-02-01']);
        $director = $this->token('ROLE_DIRECTOR');
        $payment = ['amount' => '11000.01', 'paymentDate' => '2027-02-10'];
        foreach ([$payment, [...$payment, 'confirmedAmount' => '1000.01']] as $input) {
            $this->call('POST', $row.'/payments', $input, $director);
            self::assertResponseStatusCodeSame(422);
        }
        self::assertNull($this->call('GET', $list)['items'][0]['payment']);
        $this->call('POST', $row.'/payments', [...$payment, 'confirmedAmount' => '11000.010'], $director);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('1000.01', $this->call('GET', $list)['walletBalance']);
    }

    public function testWalletSplitsPartialPaymentAndCountsCashOnlyOnce(): void
    {
        $body = $this->body();
        [$list, $row] = $this->accrualPaths([...$body, 'isSigned' => true, 'contractDate' => '2027-02-01']);
        $director = $this->token('ROLE_DIRECTOR');
        $date = ['paymentDate' => '2027-02-09'];
        $this->call('POST', $row.'/payments', $date + ['amount' => '6000'], $director);
        self::assertResponseStatusCodeSame(201);
        $this->call('POST', $row.'/payments', $date + ['amount' => '5000'], $director);
        self::assertResponseStatusCodeSame(422);
        $this->call('POST', $row.'/payments', $date + ['amount' => '5000', 'confirmedAmount' => '5000.00'], $director);
        self::assertResponseStatusCodeSame(201);
        $state = $this->call('GET', $list);
        self::assertEquals(1000, $state['walletBalance']);
        self::assertEquals(4000, $state['items'][0]['payments'][1]['appliedAmount']);
        self::assertTrue($state['items'][0]['payment']['fullyPaid']);
        $summary = $this->call('GET', '/api/accruals/debt-summary?objectId='.$body['objectId'], token: $director);
        self::assertEquals(11000, $summary['received']);
        self::assertEquals(10000, $summary['paid']);
        [$other] = $this->accrualPaths();
        self::assertEquals(0, $this->call('GET', $other)['walletBalance']);
    }

    public function testWalletPaysExistingRentInPeriodOrderAndKeepsTheSurplus(): void
    {
        if (!static::getContainer()->get(ContractPaymentService::class)->isWalletAvailable()) {
            self::markTestSkipped('Automatic wallet payments require Version20261230130000.');
        }

        [$other] = $this->accrualPaths();
        [$list, $row] = $this->accrualPaths();
        $director = $this->token('ROLE_DIRECTOR');
        $read = fn (): array => $this->call('GET', $list, token: $director);
        $december = $list.'/'.$read()['items'][2]['id'];
        $this->call('POST', $december.'/corrections', ['type' => 'discount', 'amount' => '9000.01', 'expectedAmount' => '10000'], $director);
        self::assertResponseStatusCodeSame(204);
        $date = ['paymentDate' => '2027-02-09'];
        $this->call('POST', $december.'/payments', $date + ['amount' => '8700'], $director);
        self::assertResponseStatusCodeSame(201);
        $this->call('POST', $row.'/payments', $date + ['amount' => '6000'], $director);
        self::assertResponseStatusCodeSame(201);
        $this->call('POST', $row.'/payments', $date + ['amount' => '5000', 'confirmedAmount' => '5000.00'], $director);
        self::assertResponseStatusCodeSame(201);
        $state = $read();
        self::assertEquals(0, $state['walletBalance']);
        [$february, $january, $december] = $state['items'];
        self::assertEquals(4000, $february['payments'][1]['appliedAmount']);
        self::assertTrue($december['payment']['fullyPaid']);
        self::assertTrue($december['payments'][1]['isWalletCredit']);
        self::assertEquals('300.01', $december['payments'][1]['amount']);
        self::assertEquals('699.99', $january['payments'][0]['amount']);
        self::assertEquals('9300.01', $january['remainingAmount']);

        $this->call('POST', $list.'/'.$january['id'].'/payments', $date + ['amount' => '10000', 'confirmedAmount' => '10000'], $director);
        self::assertResponseStatusCodeSame(201);
        self::assertEquals('699.99', $read()['walletBalance']);
        self::assertNull($this->call('GET', $other)['items'][2]['payment']);
    }

    public function testWalletPaysNewRentOnceAndReturnsFundsOnCancellation(): void
    {
        $body = $this->body();
        [$list, $row] = $this->accrualPaths([...$body, 'isSigned' => true, 'contractDate' => '2027-02-01']);
        $director = $this->token('ROLE_DIRECTOR');
        $read = fn (): array => $this->call('GET', $list, token: $director);
        $this->call('POST', $row.'/payments', ['amount' => '23000.05', 'confirmedAmount' => '23000.05', 'paymentDate' => '2027-02-01'], $director);
        self::assertResponseStatusCodeSame(201);
        $receipt = $read()['items'][0]['payments'][0]['id'];
        self::assertSame('13000.05', $read()['walletBalance']);
        if (!static::getContainer()->get(ContractPaymentService::class)->isWalletAvailable()) {
            $this->call('POST', $list, ['periodMonth' => '2027-03-01'], $director);
            self::assertResponseStatusCodeSame(409);
            self::assertSame('13000.05', $read()['walletBalance']);
            self::assertNotContains('2027-03-01', $read()['accruedPeriods']);
            self::markTestSkipped('Automatic wallet payments require Version20261230130000.');
        }
        $this->clock->modify('2027-03-01 12:00:00 +03:00');
        $command = new CommandTester((new Application(self::$kernel))->find('app:accruals:monthly'));
        self::assertSame(0, $command->execute([]));
        self::assertSame(0, $command->execute([]));
        $march = $read()['items'][0];
        self::assertCount(1, $march['payments']);
        self::assertTrue($march['payments'][0]['isWalletCredit']);
        self::assertTrue($march['payment']['fullyPaid']);
        self::assertSame('3000.05', $read()['walletBalance']);
        $this->call('POST', $list, ['periodMonth' => '2027-04-01'], $director);
        self::assertResponseStatusCodeSame(201);
        $april = $read()['items'][0];
        self::assertSame('6999.95', $april['remainingAmount']);
        self::assertSame('3000.05', $april['payments'][0]['amount']);
        self::assertEquals(0, $read()['walletBalance']);
        $summary = $this->call('GET', '/api/accruals/debt-summary?objectId='.$body['objectId'], token: $director);
        self::assertEquals(0, $summary['received']);
        self::assertEquals('23000.05', $summary['previousReceived']);
        $this->call('DELETE', $row.'/payments/'.$receipt, token: $director);
        self::assertResponseStatusCodeSame(409);
        foreach ([$march, $april] as $charge) {
            $this->call('DELETE', $list.'/'.$charge['id'].'/payments/'.$charge['payments'][0]['id'], token: $director);
            self::assertResponseStatusCodeSame(204);
        }
        self::assertSame('13000.05', $read()['walletBalance']);
        $this->call('DELETE', $row.'/payments/'.$receipt, token: $director);
        self::assertResponseStatusCodeSame(204);
        self::assertEquals(0, $read()['walletBalance']);
    }

    public function testDiscountRequiresCancellationOfEveryActivePayment(): void
    {
        [$list, $row] = $this->accrualPaths();
        $director = $this->token('ROLE_DIRECTOR');
        $admin = $this->token('ROLE_ADMIN');
        $read = fn (): array => $this->call('GET', $list, token: $director)['items'][0];
        $discount = ['type' => 'discount', 'expectedAmount' => '10000', 'amount' => '9900'];
        self::assertTrue($read()['canCorrect']);

        foreach (['0.01', '9999.99'] as $amount) {
            $this->call('POST', $row.'/payments', ['amount' => $amount, 'paymentDate' => '2027-02-01'], $director);
            self::assertResponseStatusCodeSame(201);
            $this->call('POST', $row.'/corrections', $discount, $director);
            self::assertResponseStatusCodeSame(409);
            self::assertFalse($read()['canCorrect']);
        }

        $paid = $read();
        self::assertTrue($paid['payment']['fullyPaid']);
        self::assertCount(2, $paid['payments']);
        self::assertNull($paid['adjustment']);
        $this->call('DELETE', $row.'/payments/'.$paid['payments'][1]['id'], token: $director);
        self::assertResponseStatusCodeSame(204);
        $this->call('POST', $row.'/corrections', $discount, $admin);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('0.01', $read()['payment']['amount']);

        $this->call('POST', $row.'/payments/cancel', ['paymentIds' => [$paid['payments'][0]['id']]], $director);
        self::assertResponseStatusCodeSame(204);
        self::assertTrue($read()['canCorrect']);
        $this->call('POST', $row.'/corrections', $discount, $director);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('9900', $read()['amount']);
    }

    public function testMultiplePaymentsReturnEachDateAndTheRemainderAfterDiscount(): void
    {
        if (!$this->em->getConnection()->fetchOne("SELECT to_regclass('contract_payment_allocations') IS NOT NULL")) {
            self::markTestSkipped('Apply Version20261202110000 to the test database first.');
        }

        [$listPath, $rowPath] = $this->accrualPaths();
        $director = $this->token('ROLE_DIRECTOR', 'Иван');
        $accountant = $this->token('ROLE_ACCOUNTANT', 'Анна', 'Петрова');
        $read = fn (): array => $this->call('GET', $listPath, token: $accountant)['items'][0];

        $this->call('POST', $rowPath.'/corrections', ['type' => 'discount', 'amount' => '8000.50', 'expectedAmount' => '10000'], $director);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('8000.50', $read()['remainingAmount']);

        $this->call('POST', $rowPath.'/payments', ['amount' => '2500.25', 'paymentDate' => '2027-01-23'], $accountant);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('5500.25', $read()['remainingAmount']);

        $this->call('POST', $rowPath.'/payments', ['amount' => '1000.20', 'paymentDate' => '2027-02-01'], $director);
        self::assertResponseStatusCodeSame(201);
        $row = $read();
        self::assertFalse($row['payment']['fullyPaid']);
        self::assertSame('4500.05', $row['remainingAmount']);
        self::assertSame(['2500.25', '1000.20'], array_column($row['payments'], 'amount'));
        self::assertSame(['2027-01-23', '2027-02-01'], array_column($row['payments'], 'date'));
        self::assertSame(['Анна Петрова', 'Иван'], array_column($row['payments'], 'createdByName'));

        $full = $this->call('POST', $rowPath.'/payments', ['full' => true], $accountant);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('4500.05', $full['amount']);
        $row = $read();
        self::assertTrue($row['payment']['fullyPaid']);
        self::assertSame('0', $row['remainingAmount']);

        $this->call('DELETE', $rowPath.'/payments/'.$row['payments'][0]['id'], token: $accountant);
        self::assertResponseStatusCodeSame(204);
        $row = $read();
        self::assertFalse($row['payment']['fullyPaid']);
        self::assertSame('2500.25', $row['remainingAmount']);
        self::assertSame(['1000.20', '4500.05'], array_column($row['payments'], 'amount'));
    }

    public function testAllocatesPaymentsAndEnforcesTheAccountantsOwnOneHourDeletionWindow(): void
    {
        if (!$this->em->getConnection()->fetchOne("SELECT to_regclass('contract_payment_allocations') IS NOT NULL")) {
            self::markTestSkipped('Apply Version20261202110000 to the test database first.');
        }

        [$listPath, $rowPath] = $this->accrualPaths();
        $accountant = $this->token('ROLE_ACCOUNTANT');
        $other = $this->token('ROLE_ACCOUNTANT');
        $director = $this->token('ROLE_DIRECTOR');
        $this->call('POST', $rowPath.'/payments', ['amount' => '2500.50', 'paymentDate' => '2027-01-23'], $accountant);
        self::assertResponseStatusCodeSame(201);
        $list = $this->call('GET', $listPath, token: $accountant);
        self::assertTrue($list['canRecordPayment']);
        self::assertFalse($list['canCorrect']);
        $row = $list['items'][0];
        self::assertSame(['fullyPaid' => false, 'amount' => '2500.50', 'date' => '2027-01-23'], $row['payment']);
        $partial = $rowPath.'/payments/'.$row['deletablePayments'][0]['id'];

        $result = $this->call('POST', $rowPath.'/payments', ['full' => true], $director);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('7499.50', $result['amount']);
        $this->call('POST', $rowPath.'/payments', ['full' => true], $director);
        self::assertResponseStatusCodeSame(422);
        $row = $this->call('GET', $listPath, token: $director)['items'][0];
        self::assertSame(['fullyPaid' => true, 'amount' => '10000.00', 'date' => '2027-02-10'], $row['payment']);
        $finalPayment = $rowPath.'/payments/'.$row['deletablePayments'][0]['id'];

        $this->call('DELETE', $partial, token: $other);
        self::assertResponseStatusCodeSame(403);
        $this->clock->modify('+59 minutes 59 seconds');
        $this->call('DELETE', $partial, token: $accountant);
        self::assertResponseStatusCodeSame(204);
        $this->call('DELETE', $partial, token: $director);
        self::assertResponseStatusCodeSame(404);

        $this->call('POST', $rowPath.'/payments', ['amount' => '200.25', 'paymentDate' => '2027-02-02'], $accountant);
        self::assertResponseStatusCodeSame(201);
        $secondPartialId = $this->call('GET', $listPath, token: $accountant)['items'][0]['deletablePayments'][0]['id'];
        $this->clock->modify('+1 hour');
        $secondPartial = $rowPath.'/payments/'.$secondPartialId;
        $this->call('DELETE', $secondPartial, token: $accountant);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->call('GET', $listPath, token: $accountant)['items'][0]['deletablePayments']);
        $this->call('DELETE', $secondPartial, token: $director);
        self::assertResponseStatusCodeSame(204);
        $this->call('DELETE', $finalPayment, token: $director);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->call('GET', $listPath)['items'][0]['payment']);
    }
}
