<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ContractPaymentInput;
use App\Entity\User;
use App\Event\ContractHistoryAction;
use App\Event\ContractHistoryEvent;
use App\Exception\InputException;
use App\Security\Role;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class ContractPaymentService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
    ) {
    }

    public function canRecord(User $actor): bool
    {
        return $this->isDirectorOrAdmin($actor) || in_array(Role::Accountant->value, $actor->getRoles(), true);
    }

    public function isAvailable(): bool
    {
        return (bool) $this->em->getConnection()->fetchOne("SELECT to_regclass('contract_payment_allocations') IS NOT NULL");
    }

    public function isDepositAvailable(): bool
    {
        return (bool) $this->em->getConnection()->fetchOne("SELECT to_regclass('uq_contract_accruals_security_deposit') IS NOT NULL");
    }

    public function securityBalanceAt(int $contractId, ?\DateTimeImmutable $at = null): ?array
    {
        return $this->securityBalances([$contractId], $at)[$contractId] ?? null;
    }

    public function securityBalances(array $contractIds, ?\DateTimeImmutable $at = null): array
    {
        if ([] === $contractIds || !$this->isDepositAvailable()) {
            return [];
        }

        $time = $this->databaseTime($at ?? $this->clock->now());
        $balances = $this->em->getConnection()->fetchAllAssociative(
            <<<'SQL'
                WITH timestamp_at AS (SELECT ?::timestamp AS value),
                active_payments AS (
                    SELECT p.id, p.contract_id, p.amount, p.is_deposit_credit
                    FROM contract_payments p CROSS JOIN timestamp_at t
                    WHERE p.contract_id IN (?) AND p.created_at <= t.value
                      AND (NOT p.is_deleted OR p.cancelled_at > t.value)
                ), receipts AS (
                    SELECT allocation.contract_accrual_id, SUM(allocation.amount) AS amount
                    FROM active_payments p
                    JOIN contract_payment_allocations allocation ON allocation.contract_payment_id = p.id
                    WHERE NOT p.is_deposit_credit
                    GROUP BY allocation.contract_accrual_id
                ), credits AS (
                    SELECT contract_id, SUM(amount) AS amount
                    FROM active_payments WHERE is_deposit_credit GROUP BY contract_id
                )
                SELECT a.contract_id, COALESCE(latest.amount, a.amount)::text AS charged,
                       GREATEST(COALESCE(latest.amount, a.amount) - COALESCE(r.amount, 0), 0)::text AS debt,
                       GREATEST(COALESCE(r.amount, 0) - COALESCE(c.amount, 0), 0)::text AS available,
                       COALESCE(r.amount, 0)::text AS received,
                       COALESCE(c.amount, 0)::text AS credited
                FROM contract_accruals a CROSS JOIN timestamp_at t
                LEFT JOIN LATERAL (
                    SELECT amount FROM contract_accruals_correction
                    WHERE contract_accrual_id = a.id AND created_at <= t.value
                    ORDER BY created_at DESC, id DESC LIMIT 1
                ) latest ON true
                LEFT JOIN receipts r ON r.contract_accrual_id = a.id
                LEFT JOIN credits c ON c.contract_id = a.contract_id
                WHERE a.is_security_deposit AND a.contract_id IN (?) AND a.created_at <= t.value
                    AND (a.deleted_at IS NULL OR a.deleted_at > t.value)
                SQL,
            [$time, $contractIds, $contractIds],
            [ParameterType::STRING, ArrayParameterType::INTEGER, ArrayParameterType::INTEGER],
        );

        return array_column($balances, null, 'contract_id');
    }

    public function creditAmount(array $balance, string $remaining): string
    {
        return $this->compare($balance['available'], $remaining) < 0 ? $balance['available'] : $remaining;
    }

    public function creditDeposit(int $contractId, array $accrual, User $actor): string
    {
        $this->requireAvailability();
        $now = $this->clock->now();
        $balance = $this->securityBalanceAt($contractId, $now);
        if (null === $balance) {
            throw new ConflictHttpException('По этому договору обеспечительный платёж не начислен.');
        }

        $amount = $this->creditAmount($balance, $this->remaining($accrual));
        if ($this->compare($amount, '0') <= 0) {
            throw new ConflictHttpException('Сумма для зачёта отсутствует. Обновите начисления.');
        }

        return $this->storePayment($contractId, $accrual, $amount, $now->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d'), $actor, $now, depositCredit: true);
    }

    private function remaining(array $accrual): string
    {
        return $this->em->getConnection()->fetchOne(
            'SELECT GREATEST(0, ?::numeric - COALESCE(SUM(allocation.amount), 0))::text FROM contract_payment_allocations allocation JOIN contract_payments payment ON payment.id = allocation.contract_payment_id WHERE allocation.contract_accrual_id = ? AND NOT payment.is_deleted',
            [$accrual['amount'], $accrual['id']],
        );
    }

    private function compare(string $left, string $right): int
    {
        return bccomp($left, $right, max(strlen(strstr($left, '.') ?: '') - 1, strlen(strstr($right, '.') ?: '') - 1, 0));
    }

    private function databaseTime(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s.u');
    }

    public function forAccruals(array $accrualIds): array
    {
        if ([] === $accrualIds) {
            return [];
        }

        $creditFlag = $this->isDepositAvailable() ? 'payment.is_deposit_credit' : 'FALSE';
        $rows = $this->em->getConnection()->fetchAllAssociative(
            <<<SQL
                SELECT allocation.contract_accrual_id, payment.id, payment.contract_id, payment.amount::text, payment.payment_date,
                       payment.created_at, payment.created_by_id, allocation.amount::text AS allocated_amount,
                       $creditFlag AS is_deposit_credit,
                       COALESCE(NULLIF(TRIM(CONCAT_WS(' ', account.firstname, account.lastname)), ''), account.email) AS created_by_name,
                       SUM(allocation.amount) OVER (PARTITION BY allocation.contract_accrual_id)::text AS period_total
                FROM contract_payment_allocations allocation
                JOIN contract_payments payment ON payment.id = allocation.contract_payment_id
                JOIN users account ON account.id = payment.created_by_id
                WHERE allocation.contract_accrual_id IN (?) AND NOT payment.is_deleted
                ORDER BY payment.payment_date DESC, payment.id DESC
                SQL,
            [$accrualIds],
            [ArrayParameterType::INTEGER],
        );

        $payments = [];
        foreach ($rows as $row) {
            $payments[(int) $row['contract_accrual_id']][] = $row;
        }

        return $payments;
    }

    public function canDelete(array $payment, User $actor, \DateTimeImmutable $now): bool
    {
        if ($this->isDirectorOrAdmin($actor)) {
            return true;
        }

        if (!in_array(Role::Accountant->value, $actor->getRoles(), true) || $actor->getId() !== (int) $payment['created_by_id']) {
            return false;
        }

        $createdAt = new \DateTimeImmutable($payment['created_at']);

        return $now >= $createdAt && $now < $this->deletionDeadline($payment, $actor);
    }

    public function deletionDeadline(array $payment, User $actor): ?\DateTimeImmutable
    {
        return $this->isDirectorOrAdmin($actor)
            ? null
            : (new \DateTimeImmutable($payment['created_at']))->add(new \DateInterval('PT1H'));
    }

    public function record(int $contractId, array $accrual, ContractPaymentInput $input, User $actor): string
    {
        $this->requireAvailability();
        $now = $this->clock->now();
        $amount = $input->amount;
        $paymentDate = $input->paymentDate;
        if ($input->full) {
            $paymentDate = $now->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d');
            $amount = $this->remaining($accrual);
        }
        if (null === $paymentDate || '' === $paymentDate) {
            throw new InputException('paymentDate', 'Укажите дату оплаты.');
        }
        if (null === $amount || !preg_match('/[1-9]/', $amount)) {
            throw new InputException('amount', $input->full ? 'По этому начислению нет суммы к оплате.' : 'Введите положительную сумму оплаты.');
        }

        if (!$input->full && ($accrual['is_security_deposit'] ?? false) && $this->compare($amount, $this->remaining($accrual)) > 0) {
            throw new InputException('amount', 'Сумма превышает остаток обеспечительного платежа к внесению.');
        }

        return $this->storePayment($contractId, $accrual, $amount, $paymentDate, $actor, $now);
    }

    private function storePayment(int $contractId, array $accrual, string $amount, string $paymentDate, User $actor, \DateTimeImmutable $now, bool $depositCredit = false): string
    {
        $connection = $this->em->getConnection();
        $sql = $depositCredit
            ? 'INSERT INTO contract_payments (contract_id, created_by_id, payment_date, amount, created_at, is_deposit_credit) VALUES (?, ?, ?, ?, ?, TRUE) RETURNING id'
            : 'INSERT INTO contract_payments (contract_id, created_by_id, payment_date, amount, created_at) VALUES (?, ?, ?, ?, ?) RETURNING id';
        $paymentId = $connection->fetchOne($sql, [$contractId, $actor->getId(), $paymentDate, $amount, $this->databaseTime($now)]);
        $connection->insert('contract_payment_allocations', [
            'contract_payment_id' => $paymentId,
            'contract_accrual_id' => $accrual['id'],
            'amount' => $amount,
        ]);

        $this->events->dispatch(new ContractHistoryEvent(
            $contractId,
            match (true) {
                $depositCredit => ContractHistoryAction::DepositCredited,
                (bool) ($accrual['is_security_deposit'] ?? false) => ContractHistoryAction::DepositReceived,
                default => ContractHistoryAction::PaymentRecorded,
            },
            $actor->getId(),
            ($accrual['is_security_deposit'] ?? false) ? null : $accrual['period_month'],
            $amount,
            paymentDate: $paymentDate,
        ));

        return $amount;
    }

    public function delete(int $contractId, int $accrualId, int $paymentId, User $actor): void
    {
        $this->requireAvailability();
        $connection = $this->em->getConnection();
        $payment = $connection->fetchAssociative(
            'SELECT payment.created_by_id, payment.created_at, payment.payment_date FROM contract_payments payment JOIN contract_payment_allocations allocation ON allocation.contract_payment_id = payment.id WHERE allocation.contract_accrual_id = ? AND payment.id = ? AND payment.contract_id = ? AND NOT payment.is_deleted FOR UPDATE OF payment',
            [$accrualId, $paymentId, $contractId],
        );

        if (false === $payment) {
            throw new NotFoundHttpException('Оплата не найдена.');
        }
        if (!$this->canDelete($payment, $actor, $this->clock->now())) {
            throw new AccessDeniedHttpException('Право на удаление этой оплаты отсутствует или прошёл час с момента внесения.');
        }
        $this->cancel($contractId, $paymentId, $payment['payment_date'], $actor);
    }

    public function deleteAll(int $contractId, int $accrualId, array $paymentIds, User $actor): void
    {
        $this->requireAvailability();
        $payments = $this->forAccruals([$accrualId])[$accrualId] ?? [];
        $currentIds = array_map(intval(...), array_column($payments, 'id'));
        sort($currentIds, SORT_NUMERIC);
        sort($paymentIds, SORT_NUMERIC);
        if ($currentIds !== $paymentIds) {
            throw new ConflictHttpException('Список платежей изменился. Обновите начисления и подтвердите удаление заново.');
        }

        $now = $this->clock->now();
        foreach ($payments as $payment) {
            if ((int) $payment['contract_id'] !== $contractId || !$this->canDelete($payment, $actor, $now)) {
                throw new AccessDeniedHttpException('Для удаления из таблицы необходимо право на отмену каждого платежа.');
            }
        }
        foreach ($payments as $payment) {
            $this->cancel($contractId, (int) $payment['id'], $payment['payment_date'], $actor);
        }
    }

    private function cancel(int $contractId, int $paymentId, string $paymentDate, User $actor): void
    {
        $connection = $this->em->getConnection();
        $depositAvailable = $this->isDepositAvailable();
        $stamp = $depositAvailable ? ['cancelled_at' => $this->databaseTime($this->clock->now())] : [];
        $connection->update('contract_payments', ['is_deleted' => true, ...$stamp], ['id' => $paymentId]);
        $depositColumns = $depositAvailable ? 'accrual.is_security_deposit, payment.is_deposit_credit' : 'FALSE AS is_security_deposit, FALSE AS is_deposit_credit';
        $allocations = $connection->fetchAllAssociative(
            'SELECT accrual.period_month, allocation.amount::text, '.$depositColumns.' FROM contract_payment_allocations allocation JOIN contract_accruals accrual ON accrual.id = allocation.contract_accrual_id JOIN contract_payments payment ON payment.id = allocation.contract_payment_id WHERE allocation.contract_payment_id = ? AND accrual.contract_id = ? ORDER BY accrual.period_month',
            [$paymentId, $contractId],
        );
        foreach ($allocations as $allocation) {
            if ($allocation['is_security_deposit']) {
                $balance = $this->securityBalanceAt($contractId);
                if (null !== $balance && $this->compare($balance['received'], $balance['credited']) < 0) {
                    throw new ConflictHttpException('Оплата обеспечения уже использована. Сначала отмените зачёт.');
                }
            }
            $this->events->dispatch(new ContractHistoryEvent(
                $contractId,
                match (true) {
                    $allocation['is_security_deposit'] => ContractHistoryAction::DepositReceiptCancelled,
                    $allocation['is_deposit_credit'] => ContractHistoryAction::DepositCreditCancelled,
                    default => ContractHistoryAction::PaymentCancelled,
                },
                $actor->getId(),
                $allocation['is_security_deposit'] ? null : $allocation['period_month'],
                $allocation['amount'],
                paymentDate: $paymentDate,
            ));
        }
    }

    private function isDirectorOrAdmin(User $actor): bool
    {
        return $actor->isAdmin() || in_array(Role::Director->value, $actor->getRoles(), true);
    }

    private function requireAvailability(): void
    {
        if (!$this->isAvailable()) {
            throw new ConflictHttpException('Учёт оплат станет доступен после обновления базы данных.');
        }
    }
}
