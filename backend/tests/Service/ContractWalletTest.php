<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ContractPaymentInput;
use App\Entity\User;
use App\Event\ContractHistoryAction;
use App\Event\ContractHistoryEvent;
use App\Service\ContractPaymentService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ContractWalletTest extends TestCase
{
    public static function credits(): iterable
    {
        yield 'partial' => ['1000.01', '10000', '1000.01'];
        yield 'fully covered' => ['12000', '10000.02', '10000.02'];
        yield 'exact' => ['10000', '10000', '10000'];
        yield 'empty' => ['0', '10000', null];
        yield 'zero charge' => ['10000', '0.00', null];
    }

    #[DataProvider('credits')]
    public function testWalletPayment(string $balance, string $charge, ?string $expected): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchOne')->willReturnCallback(static function (string $sql, array $params = []) use ($balance, $expected) {
            if (str_contains($sql, 'pg_attribute') || str_contains($sql, 'to_regclass')) {
                return true;
            }
            if (str_contains($sql, 'WITH periods')) {
                self::assertSame([7], $params);

                return $balance;
            }
            self::assertStringContainsString('is_wallet_credit', $sql);
            self::assertSame([7, null, '2027-03-01', $expected], array_slice($params, 0, 4));

            return 42;
        });
        $db->expects(null === $expected ? self::never() : self::once())->method('insert')->with('contract_payment_allocations', [
            'contract_payment_id' => 42, 'contract_accrual_id' => 55, 'amount' => $expected,
        ])->willReturn(1);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $events = new EventDispatcher();
        $recorded = [];
        $events->addListener(ContractHistoryEvent::class, static function (ContractHistoryEvent $event) use (&$recorded): void {
            $recorded[] = $event;
        });
        $payments = new ContractPaymentService($em, new MockClock('2027-02-28 21:01:00 UTC'), $events);
        $payments->applyWallet(7, 55, '2027-03-01', $charge);
        self::assertEquals(null === $expected ? [] : [
            new ContractHistoryEvent(7, ContractHistoryAction::WalletCredited, null, '2027-03-01', $expected, paymentDate: '2027-03-01'),
        ], $recorded);
    }

    public function testOverpaymentCreditsOldestDebtsWithoutDuplicatingTheReceipt(): void
    {
        $db = $this->createMock(Connection::class);
        $receipts = [];
        $db->method('fetchOne')->willReturnCallback(static function (string $sql, array $params = []) use (&$receipts) {
            if (str_contains($sql, 'to_regclass')) {
                return true;
            }
            if (str_contains($sql, 'WITH periods')) {
                self::assertCount(1, $receipts);
                self::assertSame([7], $params);

                return '1000.01';
            }
            if (str_contains($sql, 'GREATEST')) {
                return '4000';
            }
            $receipts[] = [str_contains($sql, 'is_wallet_credit'), ...array_slice($params, 0, 4)];

            return count($receipts);
        });
        $db->expects(self::once())->method('fetchAllAssociative')->willReturn([
            ['id' => 15, 'period_month' => '2026-12-01', 'remaining' => '300.03'],
            ['id' => 10, 'period_month' => '2027-01-01', 'remaining' => '900'],
            ['id' => 20, 'period_month' => '2027-02-01', 'remaining' => '1000'],
        ]);
        $allocations = [];
        $db->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$allocations): int {
            self::assertSame('contract_payment_allocations', $table);
            $allocations[] = [$data['contract_payment_id'], $data['contract_accrual_id'], $data['amount']];

            return 1;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $actor = $this->createStub(User::class);
        $actor->method('getId')->willReturn(13);
        $events = new EventDispatcher();
        $recorded = [];
        $events->addListener(ContractHistoryEvent::class, static function (ContractHistoryEvent $event) use (&$recorded): void {
            $recorded[] = [$event->action, $event->periodMonth, $event->amount];
        });
        $payments = new ContractPaymentService($em, new MockClock('2027-02-28 21:01:00 UTC'), $events);
        $input = new ContractPaymentInput(paymentDate: '2027-02-27', amount: '5000.01', confirmedAmount: '5000.01');
        self::assertSame('5000.01', $payments->record(7, ['id' => 30, 'amount' => '10000', 'period_month' => '2027-03-01'], $input, $actor));
        self::assertSame([
            [false, 7, 13, '2027-02-27', '5000.01'],
            [true, 7, null, '2027-03-01', '300.03'],
            [true, 7, null, '2027-03-01', '699.98'],
        ], $receipts);
        self::assertSame([[1, 30, '5000.01'], [2, 15, '300.03'], [3, 10, '699.98']], $allocations);
        self::assertSame([
            [ContractHistoryAction::PaymentRecorded, '2027-03-01', '5000.01'],
            [ContractHistoryAction::WalletCredited, '2026-12-01', '300.03'],
            [ContractHistoryAction::WalletCredited, '2027-01-01', '699.98'],
        ], $recorded);
    }

    public function testCannotSpendTheSameOverpaymentTwice(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturnCallback(static fn (string $sql) => str_contains($sql, 'WITH periods') ? '-0.01' : true);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $payments = new ContractPaymentService($em, new MockClock(), new EventDispatcher());
        $this->expectException(ConflictHttpException::class);
        $payments->requireSolventWallet(7);
    }
}
