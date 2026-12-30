<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\AccrualRegistryQuery;
use App\Dto\AccrualReportQuery;
use App\Dto\ContractAccrualCorrectionInput;
use App\Dto\ContractAccrualListQuery;
use App\Dto\ContractPaymentInput;
use App\Entity\Contract;
use App\Entity\ContractAccrualType;
use App\Entity\ContractPaymentOrder;
use App\Entity\ContractPaymentPeriod;
use App\Entity\ContractPaymentTerms;
use App\Entity\ContractUtilityPayment;
use App\Entity\LandLord;
use App\Entity\User;
use App\Entity\UtilityAccrualStatus;
use App\Event\ContractHistoryAction;
use App\Event\ContractHistoryEvent;
use App\Exception\InputException;
use App\Security\Role;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class ContractAccrualService
{
    private const ACCOUNTING_START = '2026-12-01';
    private const TIME_ZONE = 'Europe/Moscow';
    private const LEGACY_HOLIDAY_LABEL = 'Каникулы';
    private const CONTRACT_RECALCULATION_LABEL = 'Перерасчёт по договору';
    private const CORRECTION_LABELS = [
        'manual' => 'Ручная корректировка',
        'discount' => 'Скидка',
        'restore' => 'Полное начисление',
    ];
    private const LATEST_CORRECTION_JOIN = <<<'SQL'
        LEFT JOIN LATERAL (
            SELECT id, amount, monthly_payment, comment, created_at
            FROM contract_accruals_correction
            WHERE contract_accrual_id = a.id
            ORDER BY created_at DESC, id DESC
            LIMIT 1
        ) c ON true
        SQL;

    private const MISSING_DEPOSIT = <<<'SQL'
        contract.security_payment > 0 AND NOT EXISTS (
            SELECT 1 FROM contract_accruals deposit
            WHERE deposit.contract_id = contract.id AND deposit.is_security_deposit AND deposit.deleted_at IS NULL
        )
        SQL;

    private const ACTIVE_PAYMENTS_JOIN = <<<'SQL'
        LEFT JOIN LATERAL (
            SELECT SUM(allocation.amount) AS amount
            FROM contract_payment_allocations allocation
            JOIN contract_payments payment ON payment.id = allocation.contract_payment_id
            WHERE allocation.contract_accrual_id = a.id AND NOT payment.is_deleted
        ) paid ON true
        SQL;

    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private ContractPaymentService $payments,
        private EntityHistoryService $history,
        private EventDispatcherInterface $events,
        private ServiceSettingsService $settings,
    ) {
    }

    public function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone(self::TIME_ZONE))->setTime(0, 0);
    }

    public function contractPaymentDueDate(Contract $contract): ?\DateTimeImmutable
    {
        $start = $contract->getContractDate();
        $end = $contract->getEffectiveEnd();
        if (!$contract->isSigned() || $contract->isDeleted() || $end < $start) {
            return null;
        }

        $today = $this->today();
        $zone = $today->getTimezone();
        $start = new \DateTimeImmutable($start->format('Y-m-d'), $zone);
        $end = new \DateTimeImmutable($end->format('Y-m-d'), $zone);
        $terms = $contract->getPaymentTerms();
        $period = $terms->period->start(min(max($today, $start), $end));
        $signedDay = ContractPaymentOrder::Advance === $terms->order && $period == $terms->period->start($start)
            ? $this->firstSignedDay($contract)
            : null;

        return $terms->dueDate($period, $start, $end, $signedDay);
    }

    public function list(
        ?Contract $contract,
        int $page,
        User $actor,
        AccrualRegistryQuery|ContractAccrualListQuery $filters,
        bool $paginate = true,
        array $reportContractIds = [],
    ): array {
        $withActions = $paginate || [] !== $reportContractIds;
        $connection = $this->em->getConnection();
        $pageSize = $filters->pageSize;
        [
            $source, $params, $paramTypes, $paymentsAvailable, $depositAvailable, $depositFlag,
            $today, $accruedPeriods, $difference,
        ] = $this->accrualListSelection($contract, $filters, $reportContractIds);
        $holidayAvailable = $withActions && (bool) $connection->fetchOne("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'contract_accruals'::regclass AND attname = 'is_holiday' AND NOT attisdropped)");
        $holidayColumns = $holidayAvailable ? 'a.is_holiday, a.amount::text AS base_amount, contract.holiday_until,' : '';
        $paidAmountSql = $paymentsAvailable ? 'COALESCE(paid.amount, 0)' : '0';
        $paidAmountSql = "CASE WHEN $depositFlag THEN $paidAmountSql ELSE LEAST(COALESCE(c.amount, a.amount), $paidAmountSql) END";
        $dueDate = $this->dueDateSql($depositFlag);
        $debt = $this->debtSql('COALESCE(c.amount, a.amount) - '.$paidAmountSql, $depositFlag, $today);
        $accrualTypeOrder = "CASE WHEN a.utility_status IS NOT NULL THEN 1 WHEN $depositFlag THEN 2 ELSE 0 END";
        $order = ListSort::sql($filters->sort, [
            'contract' => 'LOWER(contract.contract_num)', 'objectName' => 'LOWER(object.name)',
            'renterName' => 'LOWER(renter.name)',
            'periodMonth' => null === $contract ? "ROW($accrualTypeOrder, a.period_month)" : 'a.period_month',
            'accrualType' => $accrualTypeOrder,
            'amount' => 'COALESCE(c.amount, a.amount)',
            'payment' => "ROW(CASE a.utility_status WHEN 'partial' THEN 1 WHEN 'paid' THEN 2 WHEN 'cancelled' THEN -1 ELSE CASE WHEN $paidAmountSql = 0 THEN 0 WHEN $paidAmountSql < COALESCE(c.amount, a.amount) THEN 1 ELSE 2 END END, $paidAmountSql)",
            'remainingAmount' => "CASE WHEN a.utility_status IS NULL THEN $debt END",
        ], "a.period_month DESC, ($difference) DESC NULLS LAST, a.id DESC");
        $sql = <<<SQL
                SELECT a.id, a.period_month, a.period_start AS base_start, a.period_end AS base_end,
                       $holidayColumns
                       $depositFlag AS is_security_deposit, a.utility_status, a.billing_months,
                       CASE WHEN a.utility_status IS NULL THEN $dueDate ELSE utility.due_date END AS due_date,
                       utility.has_debt AS utility_debt,
                       ($debt)::text AS debt_amount,
                       a.monthly_payment::text AS base_rate, COALESCE(c.amount, a.amount)::text AS amount,
                       c.id AS correction_id, c.comment AS correction_comment,
                       COALESCE((
                           SELECT amount
                           FROM contract_accruals_correction
                           WHERE c.comment = 'Скидка' AND contract_accrual_id = a.id
                             AND (created_at, id) < (c.created_at, c.id)
                           ORDER BY created_at DESC, id DESC
                           LIMIT 1
                       ), a.amount)::text AS previous_amount,
                       contract.id AS contract_id, contract.contract_num, contract.monthly_payment::text AS current_rate,
                       object.name AS object_name, renter.name AS renter_name, type.name AS contract_type_name
                $source
                ORDER BY $order
                SQL;
        $rows = $paginate
            ? $connection->fetchAllAssociative(
                $sql.' LIMIT ? OFFSET ?',
                [...$params, $pageSize, ($page - 1) * $pageSize],
                [...$paramTypes, ParameterType::INTEGER, ParameterType::INTEGER],
            )
            : $connection->fetchAllAssociative($sql, $params, $paramTypes);

        $payments = [];
        if ($paymentsAvailable) {
            foreach (array_chunk(array_column($rows, 'id'), 1000) as $ids) {
                $payments += $this->payments->forAccruals($ids);
            }
        }
        $now = $this->clock->now();
        $balances = $withActions && $depositAvailable
            ? $this->payments->securityBalances(null === $contract ? array_unique(array_column($rows, 'contract_id')) : [$contract->getId()], $now)
            : [];
        $items = [];
        $canCorrect = $this->canCorrect($actor);
        $canRestore = $withActions && $canCorrect;
        $todayDate = $today->format('Y-m-d');
        $hasCorrections = $canCorrect;
        foreach ($rows as $row) {
            $contractId = (int) $row['contract_id'];
            $utilityStatus = null === $row['utility_status'] ? null : UtilityAccrualStatus::from($row['utility_status']);
            $accrualType = ContractAccrualType::classify((bool) $row['is_security_deposit'], $utilityStatus);
            $base = [
                'id' => (int) $row['id'],
                'periodMonth' => $row['period_month'],
                'periodStart' => $row['base_start'],
                'periodEnd' => $row['base_end'],
                'billingMonths' => (int) $row['billing_months'],
                'paymentDueDate' => $row['due_date'],
                'paymentDueReached' => null !== $row['due_date'] && $row['due_date'] <= $todayDate,
                'accrualType' => $accrualType->value,
                'canDeleteAccrual' => $withActions && $actor->isAdmin() && empty($payments[$row['id']])
                    && !in_array($utilityStatus, [UtilityAccrualStatus::Paid, UtilityAccrualStatus::Partial], true),
                'canEditAmount' => $withActions && null === $utilityStatus && $actor->isAdmin(),
                'isHoliday' => (bool) ($row['is_holiday'] ?? false),
                'contract' => ['id' => $contractId, 'contractNum' => $row['contract_num'], 'monthlyPayment' => $row['current_rate']],
                'objectName' => $row['object_name'],
                'renterName' => $row['renter_name'],
                'contractTypeName' => $row['contract_type_name'],
            ];
            if (null !== $utilityStatus) {
                $items[] = [
                    ...$base,
                    'amount' => null,
                    'utility' => [
                        'status' => $utilityStatus->value,
                        'hasDebt' => (bool) $row['utility_debt'],
                        'canRecordPayment' => $withActions && $this->payments->canRecord($actor),
                        'canCancel' => $withActions && $this->canCorrect($actor),
                    ],
                    'adjustment' => null,
                    'isSecurityDeposit' => false,
                    'depositCreditAmount' => '0',
                    'canCorrect' => false,
                    'discount' => null,
                    'fullAccrual' => null,
                    'remainingAmount' => null,
                    'debtAmount' => null,
                    'payment' => null,
                    'payments' => [],
                    'deletablePayments' => [],
                ];
                continue;
            }

            $periodPayments = $payments[(int) $row['id']] ?? [];
            $latest = $periodPayments[0] ?? null;
            $totalPaid = $latest['period_total'] ?? '0';
            $fullyPaid = null !== $latest && $this->compareAmounts($totalPaid, $row['amount']) >= 0;
            if ($fullyPaid && !$row['is_security_deposit'] && $this->compareAmounts($totalPaid, $row['amount']) > 0) {
                $totalPaid = $row['amount'];
            }
            $remainingAmount = $fullyPaid ? '0' : bcsub($row['amount'], $totalPaid, $this->amountScale($row['amount'], $totalPaid));
            $postedPayments = [];
            $deletablePayments = [];
            foreach ($periodPayments as $payment) {
                $applied = $payment['allocated_amount'];
                if ($fullyPaid && !$row['is_security_deposit']) {
                    $before = $payment['paid_before'];
                    $left = bcsub($row['amount'], $before, $this->amountScale($row['amount'], $before));
                    if ($this->compareAmounts($left, $applied) < 0) {
                        $applied = $this->compareAmounts($left, '0') > 0 ? $left : '0';
                    }
                }
                $postedPayments[] = [
                    'id' => (int) $payment['id'],
                    'amount' => $payment['allocated_amount'],
                    'appliedAmount' => $applied,
                    'date' => $payment['payment_date'],
                    'createdByName' => $payment['created_by_name'],
                    'isWalletCredit' => (bool) $payment['is_wallet_credit'],
                    'isDepositCredit' => (bool) $payment['is_deposit_credit'],
                ];
                if ($withActions && $this->payments->canDelete($payment, $actor, $now)) {
                    $deletablePayments[] = [
                        'id' => (int) $payment['id'],
                        'amount' => $payment['amount'],
                        'date' => $payment['payment_date'],
                        'deleteUntil' => $this->payments->deletionDeadline($payment, $actor)?->format(\DateTimeInterface::ATOM),
                    ];
                }
            }
            $adjustment = $this->adjustment($row['correction_comment']);
            $lawyerCanCorrect = $withActions && $this->canCorrectHoliday($actor, $row, $todayDate);
            $isDeposit = ContractAccrualType::SecurityDeposit === $accrualType;
            $rowCanCorrect = !$isDeposit && [] === $periodPayments && ($canCorrect || $lawyerCanCorrect);
            $creditAmount = !$isDeposit && isset($balances[$contractId]) && $this->payments->canRecord($actor)
                ? $this->payments->creditAmount($balances[$contractId], $remainingAmount)
                : '0';
            $hasCorrections = $hasCorrections || $rowCanCorrect;
            $fullAccrual = ($canRestore || $lawyerCanCorrect) && null !== $adjustment ? [
                'amount' => $this->fullAccrual($contractId, $row)['amount'],
                'correctionId' => (int) $row['correction_id'],
            ] : null;
            $items[] = [
                ...$base,
                'amount' => $row['amount'],
                'utility' => null,
                'adjustment' => self::CORRECTION_LABELS['manual'] === $row['correction_comment'] ? 'manual' : $adjustment,
                'isSecurityDeposit' => $isDeposit,
                'depositCreditAmount' => $creditAmount,
                'canCorrect' => $rowCanCorrect,
                'discount' => 'discount' === $adjustment ? $this->discount($row['previous_amount'], $row['amount']) : null,
                'fullAccrual' => $fullAccrual,
                'remainingAmount' => $remainingAmount,
                'debtAmount' => $row['debt_amount'],
                'payment' => null === $latest ? null : [
                    'fullyPaid' => $fullyPaid,
                    'amount' => $totalPaid,
                    'date' => $latest['payment_date'],
                ],
                'payments' => array_reverse($postedPayments),
                'deletablePayments' => $deletablePayments,
            ];
        }

        $securityBalance = null === $contract ? null : $this->presentSecurityBalance($contract, $balances[$contract->getId()] ?? null);
        $canAddAccrual = null !== $contract && $this->payments->canRecord($actor);
        $totals = null;
        if ($paginate && null === $contract) {
            $moneyOnly = 'FILTER (WHERE a.utility_status IS NULL)';
            $totals = $connection->fetchAssociative(
                <<<SQL
                    SELECT COUNT(*) AS total,
                           COALESCE(SUM(COALESCE(c.amount, a.amount)) $moneyOnly, 0)::text AS charged,
                           COALESCE(SUM($paidAmountSql) $moneyOnly, 0)::text AS paid,
                           COALESCE(SUM($debt) $moneyOnly, 0)::text AS remaining
                    $source
                    SQL,
                $params,
                $paramTypes,
            );
        }

        return [
            'items' => $items,
            ...(null !== $contract ? ['accruedPeriods' => $accruedPeriods] : []),
            'canChargeDeposit' => ($securityBalance['missing'] ?? false) && $this->canChargeDeposit($actor),
            'canAddAccrual' => $canAddAccrual,
            ...($canAddAccrual ? $this->accrualPeriodOptions($contract) : ['nextAccrualPeriod' => null, 'availableAccrualPeriods' => []]),
            'canRecordPayment' => $paymentsAvailable && $this->payments->canRecord($actor),
            'canCorrect' => $hasCorrections,
            'securityBalance' => $securityBalance,
            'walletBalance' => null === $contract ? null : $this->walletBalance($contract),
            ...($totals ? ['totals' => [
                'charged' => $totals['charged'],
                'paid' => $totals['paid'],
                'remaining' => $totals['remaining'],
            ]] : []),
            'total' => $paginate ? (int) ($totals['total'] ?? $connection->fetchOne("SELECT COUNT(*) $source", $params, $paramTypes)) : count($items),
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    public function debtReportSummary(AccrualRegistryQuery $input, User $actor): array
    {
        if (!$this->canViewFinancialReports($actor)) {
            throw new AccessDeniedHttpException('У вас нет прав для этого отчёта.');
        }

        // Use the same report selection and include settled rows when computing the payment ratio.
        $filters = new AccrualRegistryQuery(
            activeOnly: $input->activeOnly,
            periodMonth: $input->periodMonth,
            renterId: $input->renterId,
            objectId: $input->objectId,
            unpaidOnly: false,
            accrualType: $input->accrualType,
            allPeriods: $input->allPeriods,
        );
        [
            $source, $params, $paramTypes, $paymentsAvailable, , $depositFlag,
            $today, , $difference,
        ] = $this->accrualListSelection(null, $filters, []);
        $connection = $this->em->getConnection();
        $amount = 'GREATEST(COALESCE(c.amount, a.amount), 0)';
        $balance = "GREATEST($difference, 0)";
        $debt = $this->debtSql($difference, $depositFlag, $today);
        $missingDeposits = '';
        if (null === $filters->accrualType || ContractAccrualType::SecurityDeposit === $filters->accrualType) {
            // Like unpaid deposits, carry the debt forward from the month of signature.
            $scope = $this->registryScope($filters, $params, $paramTypes);
            if (!$filters->allPeriods) {
                $month = $filters->periodMonth ?? $today->format('Y-m-01');
                $until = (new \DateTimeImmutable($month, $today->getTimezone()))->modify('first day of next month');
                $scope .= ' AND LEAST(contract.valid_from, (SELECT MIN(h.valid_from) FROM contracts_history h WHERE h.id = contract.id AND h.is_signed)) < ?';
                $params[] = $until->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $paramTypes[] = ParameterType::STRING;
            }
            $missing = self::MISSING_DEPOSIT;
            $missingDeposits = <<<SQL
                UNION ALL
                SELECT object.id, object.name, object.land_lord_id, 0, SUM(contract.security_payment), 0, 0, 0, 0, 0, 0
                FROM contracts contract
                JOIN spaces space ON space.id = contract.space_id
                JOIN objects object ON object.id = space.object_id
                WHERE contract.is_signed AND NOT contract.is_deleted AND $missing
                    $scope
                GROUP BY object.id
                SQL;
        }
        $debts = $connection->fetchAllAssociative(
            <<<SQL
                WITH amounts AS (
                    SELECT object.id AS object_id, object.name AS object_name, object.land_lord_id,
                           COALESCE(SUM($debt) FILTER (WHERE a.utility_status IS NULL AND NOT ($depositFlag)), 0) AS rent_due,
                           COALESCE(SUM($debt) FILTER (WHERE a.utility_status IS NULL AND ($depositFlag)), 0) AS deposit_due,
                           COALESCE(SUM($amount) FILTER (WHERE a.utility_status IS NULL), 0) AS charged,
                           COALESCE(SUM(GREATEST($amount - $balance, 0)) FILTER (WHERE a.utility_status IS NULL), 0) AS paid,
                           COUNT(*) FILTER (WHERE utility.has_debt) AS utility_debt,
                           COUNT(*) FILTER (WHERE a.utility_status = 'unpaid') AS utility_unpaid,
                           COUNT(*) FILTER (WHERE a.utility_status = 'partial') AS utility_partial,
                           COUNT(*) FILTER (WHERE a.utility_status = 'paid') AS utility_paid
                    $source
                    GROUP BY object.id
                    $missingDeposits
                ), debts AS (
                    SELECT object_id, object_name, land_lord_id,
                           COALESCE(SUM(rent_due), 0) AS rent_due, COALESCE(SUM(deposit_due), 0) AS deposit_due,
                           COALESCE(SUM(charged), 0) AS charged, COALESCE(SUM(paid), 0) AS paid,
                           SUM(utility_debt) AS utility_debt, SUM(utility_unpaid) AS utility_unpaid, SUM(utility_partial) AS utility_partial, SUM(utility_paid) AS utility_paid
                    FROM amounts
                    GROUP BY GROUPING SETS ((), (object_id, object_name, land_lord_id))
                )
                SELECT debts.object_id, debts.object_name, colors.color, rent_due::text, deposit_due::text,
                       (rent_due + deposit_due)::text AS remaining, charged::text, paid::text,
                       utility_debt, utility_unpaid, utility_partial, utility_paid
                FROM debts
                LEFT JOIN entity_colors colors ON colors.entity_type = ? AND colors.entity_id = debts.land_lord_id
                WHERE debts.object_id IS NULL OR rent_due + deposit_due > 0
                ORDER BY debts.object_id IS NULL DESC, rent_due + deposit_due DESC, debts.object_id
                SQL,
            [...$params, LandLord::colorType()],
            [...$paramTypes, ParameterType::STRING],
        );
        $totals = array_shift($debts);
        $byObject = array_map(static fn (array $row): array => [
            'id' => (int) $row['object_id'],
            'name' => $row['object_name'],
            'color' => $row['color'],
            'amount' => $row['remaining'],
        ], $debts);

        $month = null === $input->periodMonth
            ? $today->modify('first day of this month')
            : new \DateTimeImmutable($input->periodMonth, $today->getTimezone());
        $byDate = $paymentsAvailable ? $this->receiptTotalsByDate($filters, $month) : [];

        $previous = $current = '0';
        $days = [];
        $nextMonth = $month->modify('first day of next month');
        for ($day = $month->modify('first day of last month'); $day < $nextMonth; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $value = $byDate[$date] ?? '0';
            if ($day < $month) {
                $previous = bcadd($previous, $value, $this->amountScale($previous, $value));
                continue;
            }

            $current = bcadd($current, $value, $this->amountScale($current, $value));
            $days[] = ['date' => $date, 'amount' => $value];
        }

        return [
            'periodMonth' => $input->allPeriods ? null : $month->format('Y-m-d'),
            'paymentMonth' => $month->format('Y-m-d'),
            'rentDue' => $totals['rent_due'],
            'depositDue' => $totals['deposit_due'],
            'remaining' => $totals['remaining'],
            'charged' => $totals['charged'],
            'paid' => $totals['paid'],
            'utilityDebt' => (int) $totals['utility_debt'],
            'utilityUnpaid' => (int) $totals['utility_unpaid'],
            'utilityPartial' => (int) $totals['utility_partial'],
            'utilityPaid' => (int) $totals['utility_paid'],
            'received' => $current,
            'previousReceived' => $previous,
            'receivedChangePercent' => $this->percentageChange($current, $previous),
            'days' => $days,
            'objectDebts' => $byObject,
        ];
    }

    private function receiptTotalsByDate(AccrualRegistryQuery $input, \DateTimeImmutable $month): array
    {
        // Compare both months by the date of receipt, regardless of the accrual's own period.
        $filters = new AccrualRegistryQuery(
            activeOnly: $input->activeOnly,
            renterId: $input->renterId,
            objectId: $input->objectId,
            unpaidOnly: false,
            accrualType: $input->accrualType,
            allPeriods: true,
        );
        [$source, $params, $paramTypes, , $depositAvailable] = $this->accrualListSelection(null, $filters, []);
        $creditFlag = $depositAvailable ? 'payment.is_deposit_credit' : 'FALSE';
        if ($this->payments->isWalletAvailable()) {
            $creditFlag .= ' OR payment.is_wallet_credit';
        }

        return $this->em->getConnection()->fetchAllKeyValue(
            <<<SQL
                WITH selected AS (SELECT a.id $source AND a.utility_status IS NULL)
                SELECT payment.payment_date AS day, SUM(allocation.amount)::text AS amount
                FROM selected
                JOIN contract_payment_allocations allocation ON allocation.contract_accrual_id = selected.id
                JOIN contract_payments payment ON payment.id = allocation.contract_payment_id
                WHERE NOT payment.is_deleted AND NOT ($creditFlag)
                  AND payment.payment_date >= ? AND payment.payment_date < ?
                GROUP BY payment.payment_date
                SQL,
            [...$params, $month->modify('first day of last month')->format('Y-m-d'), $month->modify('first day of next month')->format('Y-m-d')],
            [...$paramTypes, ParameterType::STRING, ParameterType::STRING],
        );
    }

    private function accrualListSelection(
        ?Contract $contract,
        AccrualRegistryQuery|ContractAccrualListQuery $filters,
        array $reportContractIds,
    ): array {
        $connection = $this->em->getConnection();
        $paymentsAvailable = $this->payments->isAvailable();
        $depositAvailable = $this->payments->isDepositAvailable();
        $depositFlag = $depositAvailable ? 'a.is_security_deposit' : 'FALSE';
        $today = $this->today();
        $filter = 'NOT contract.is_deleted AND a.deleted_at IS NULL';
        $params = [];
        $paramTypes = [];
        $accruedPeriods = [];
        if (null !== $contract) {
            $filter .= ' AND a.contract_id = ? AND (contract.is_signed OR a.is_holiday)';
            $params[] = $contract->getId();
            $paramTypes[] = ParameterType::INTEGER;
            $accruedPeriods = $connection->fetchFirstColumn(
                "SELECT DISTINCT a.period_month FROM contract_accruals a JOIN contracts contract ON contract.id = a.contract_id WHERE $filter ORDER BY a.period_month DESC",
                $params,
                $paramTypes,
            );
        } else {
            $filter .= ' AND contract.is_signed';
        }

        if ([] !== $reportContractIds) {
            $filter .= " AND contract.id IN (?) AND NOT ($depositFlag)";
            $params[] = $reportContractIds;
            $paramTypes[] = ArrayParameterType::INTEGER;
        }

        $paid = '';
        $difference = 'COALESCE(c.amount, a.amount)';
        if ($paymentsAvailable) {
            $paid = self::ACTIVE_PAYMENTS_JOIN;
            if (null === $contract) {
                $difference .= ' - COALESCE(paid.amount, 0)';
            }
        }

        if ($filters instanceof ContractAccrualListQuery && null !== $filters->accrualId) {
            $filter .= ' AND a.id = ?';
            $params[] = $filters->accrualId;
            $paramTypes[] = ParameterType::INTEGER;
        }
        if ($filters instanceof ContractAccrualListQuery && null !== $filters->periodMonth) {
            $filter .= ' AND (?::date <@ daterange(a.period_month, (a.period_month + make_interval(months => a.billing_months))::date))';
            $params[] = $filters->periodMonth;
            $paramTypes[] = ParameterType::STRING;
        }
        $filter .= match ($filters->accrualType) {
            ContractAccrualType::Rent => " AND a.utility_status IS NULL AND NOT ($depositFlag)",
            ContractAccrualType::Utility => ' AND a.utility_status IS NOT NULL',
            ContractAccrualType::SecurityDeposit => " AND a.utility_status IS NULL AND $depositFlag",
            null => '',
        };

        if ($filters instanceof AccrualRegistryQuery) {
            if (!$filters->allPeriods) {
                $month = $filters->periodMonth ?? $today->format('Y-m-01');
                $filter .= " AND (?::date <@ daterange(a.period_month, (a.period_month + make_interval(months => a.billing_months))::date)
                    OR ($depositFlag AND a.period_month <= ? AND ($difference) > 0))";
                $params[] = $month;
                $params[] = $month;
                $paramTypes[] = ParameterType::STRING;
                $paramTypes[] = ParameterType::STRING;
            }
            if ($filters->activeOnly) {
                $filter .= " AND (?::date BETWEEN contract.contract_date AND LEAST(contract.expiry_date, contract.annulment_date) OR ($depositFlag AND ($difference) > 0))";
                $params[] = $today->format('Y-m-d');
                $paramTypes[] = ParameterType::STRING;
            }
            if ($filters->unpaidOnly ?? $filters->debtOnly ?? true) {
                $filter .= " AND (($difference) > 0 OR a.utility_status IN ('unpaid', 'partial'))";
            }
            if (null === $filters->unpaidOnly && true === $filters->debtOnly) {
                $dueDate = $this->dueDateSql($depositFlag);
                $filter .= " AND (utility.has_debt OR (a.utility_status IS NULL AND $dueDate <= ?::date))";
                $params[] = $today->format('Y-m-d');
                $paramTypes[] = ParameterType::STRING;
            }
            $filter .= $this->registryScope($filters, $params, $paramTypes);
        }

        $terms = $this->settings->utilityPayment();
        $month = ContractPaymentOrder::Credit === $terms->paymentOrder ? "(a.period_month + INTERVAL '1 month')::date" : 'a.period_month';
        $offset = ($terms->paymentDueDay ?? 31) - 1;
        $date = $today->format('Y-m-d');
        $latestCorrection = self::LATEST_CORRECTION_JOIN;
        $source = <<<SQL
                FROM contract_accruals a
                CROSS JOIN LATERAL (
                    SELECT CASE WHEN a.utility_status IN ('unpaid', 'partial', 'paid')
                        THEN LEAST($month + $offset, ($month + INTERVAL '1 month' - INTERVAL '1 day')::date)
                    END AS due_date
                ) deadline
                CROSS JOIN LATERAL (
                    SELECT deadline.due_date, a.utility_status IN ('unpaid', 'partial') AND deadline.due_date <= DATE '$date' AS has_debt
                ) utility
                JOIN contracts contract ON contract.id = a.contract_id
                JOIN contract_types type ON type.id = contract.contract_type_id
                JOIN spaces space ON space.id = contract.space_id
                JOIN objects object ON object.id = space.object_id
                JOIN renters renter ON renter.id = contract.renter_id
                $latestCorrection
                $paid
                WHERE $filter
            SQL;

        return [
            $source, $params, $paramTypes, $paymentsAvailable, $depositAvailable, $depositFlag,
            $today, $accruedPeriods, $difference,
        ];
    }

    private function registryScope(AccrualRegistryQuery $filters, array &$params, array &$paramTypes): string
    {
        $filter = '';
        foreach (['contract.renter_id' => $filters->renterId, 'space.object_id' => $filters->objectId] as $column => $id) {
            if (null !== $id) {
                $filter .= " AND $column = ?";
                $params[] = $id;
                $paramTypes[] = ParameterType::INTEGER;
            }
        }

        return $filter;
    }

    private function dueDateSql(string $depositFlag): string
    {
        return "COALESCE(a.payment_due_date, CASE WHEN $depositFlag THEN a.period_start ELSE a.period_month + 4 END)";
    }

    private function debtSql(string $balance, string $depositFlag, \DateTimeImmutable $today): string
    {
        $due = $this->dueDateSql($depositFlag);
        $date = $today->format('Y-m-d');

        return "CASE WHEN contract.is_signed AND a.utility_status IS NULL AND $due <= DATE '$date' THEN GREATEST($balance, 0) ELSE 0 END";
    }

    public function accrualReport(AccrualReportQuery $input, User $actor): array
    {
        [$source, $filter, $params, $contractAmount, $rentAmount, $utilityRequired, $utilityAccrued, $canAddRent, $canAddUtility] =
            $this->accrualReportSelection($input, $actor);
        $connection = $this->em->getConnection();
        $pageSize = $input->pageSize;
        $periodMonth = $params['month'];
        $latestCorrection = self::LATEST_CORRECTION_JOIN;
        $order = ListSort::sql($input->sort, [
            'contractNum' => 'LOWER(contract.contract_num)',
            'renterName' => 'LOWER(renter.name)',
            'objectName' => 'LOWER(object.name)',
            'contractAmount' => $contractAmount,
            'rent' => $rentAmount,
            'utility' => "CASE WHEN $utilityAccrued THEN 2 WHEN $utilityRequired THEN 1 ELSE 0 END",
        ], 'LOWER(renter.name), LOWER(contract.contract_num), contract.id ASC');
        $contracts = $connection->fetchAllAssociative(
            <<<SQL
                SELECT contract.id, contract.contract_num, ($canAddRent OR $canAddUtility) AS can_add_accrual,
                       renter.name AS renter_name, type.name AS contract_type_name,
                       object.name AS object_name, $utilityRequired AS utility_required,
                       ($contractAmount)::text AS contract_amount, ($rentAmount)::text AS rent_amount,
                       COALESCE($rentAmount < $contractAmount, false) AS rent_below_monthly_payment
                $source
                $latestCorrection
                $filter
                ORDER BY $order
                LIMIT :limit OFFSET :offset
                SQL,
            [...$params, 'limit' => $pageSize, 'offset' => ($input->page - 1) * $pageSize],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $items = [];
        foreach ($contracts as $contract) {
            $id = (int) $contract['id'];
            $items[$id] = [
                'id' => $id,
                'contractNum' => $contract['contract_num'],
                'renterName' => $contract['renter_name'],
                'contractTypeName' => $contract['contract_type_name'],
                'objectName' => $contract['object_name'],
                'contractAmount' => $contract['contract_amount'],
                'rentAmount' => $contract['rent_amount'],
                'periodMonth' => $periodMonth,
                'utilityRequired' => (bool) $contract['utility_required'],
                'rentBelowMonthlyPayment' => (bool) $contract['rent_below_monthly_payment'],
                'rent' => null,
                'utility' => null,
                'canAddAccrual' => (bool) $contract['can_add_accrual'],
            ];
        }

        if ([] !== $items) {
            $accruals = $this->list(
                null,
                1,
                $actor,
                new AccrualRegistryQuery(activeOnly: false, periodMonth: $periodMonth, unpaidOnly: false),
                paginate: false,
                reportContractIds: array_keys($items),
            );
            foreach ($accruals['items'] as $accrual) {
                $id = $accrual['contract']['id'];
                $type = $accrual['accrualType'];
                if ('rent' !== $type || null === $items[$id]['rent'] || !$accrual['isHoliday']) {
                    $items[$id][$type] = $accrual;
                }
            }
        }

        $totals = $this->accrualReportTotals($source, $filter, $params, $contractAmount, $rentAmount);

        return [
            'items' => array_values($items),
            'total' => (int) $totals['total'],
            'page' => $input->page,
            'pageSize' => $pageSize,
            'totals' => [
                'contractAmount' => $totals['contract_amount'],
                'rent' => $totals['rent'],
                'difference' => bcsub($totals['rent'], $totals['contract_amount'], $this->amountScale($totals['rent'], $totals['contract_amount'])),
            ],
        ];
    }

    public function accrualReportSummary(AccrualReportQuery $input, User $actor): array
    {
        [$source, $filter, $params, $contractAmount, $rentAmount, , $utilityAccrued, $canAddRent, $canAddUtility] =
            $this->accrualReportSelection($input, $actor);
        $latestCorrection = self::LATEST_CORRECTION_JOIN;
        $missingDeposit = self::MISSING_DEPOSIT;
        $rows = $this->em->getConnection()->fetchAllAssociative(
            <<<SQL
                WITH totals AS (
                    SELECT renter.id AS renter_id, renter.name AS renter_name,
                           COALESCE(SUM($contractAmount), 0) AS contract_amount,
                           COALESCE(SUM($rentAmount), 0) AS rent,
                           COUNT(*) FILTER (WHERE a.id IS NOT NULL) AS rent_posted,
                           COUNT(*) FILTER (WHERE $canAddRent) AS rent_missing,
                           COUNT(*) FILTER (WHERE $missingDeposit) AS deposit_missing,
                           COUNT(*) FILTER (WHERE $utilityAccrued) AS utility_posted,
                           COUNT(*) FILTER (WHERE $canAddUtility) AS utility_missing
                    $source
                    $latestCorrection
                    $filter
                    GROUP BY GROUPING SETS ((), (renter.id, renter.name))
                )
                SELECT renter_id, renter_name, contract_amount::text, rent::text,
                       rent_posted, rent_missing, deposit_missing, utility_posted, utility_missing
                FROM totals
                WHERE renter_id IS NULL OR rent > 0
                ORDER BY renter_id IS NULL DESC, totals.rent DESC, renter_id
                SQL,
            $params,
        );
        $totals = array_shift($rows);
        $tenantAccruals = array_map(static fn (array $row): array => [
            'id' => (int) $row['renter_id'],
            'name' => $row['renter_name'],
            'amount' => $row['rent'],
        ], $rows);

        $previousMonth = (new \DateTimeImmutable($params['month']))->modify('first day of previous month');
        $previous = $this->accrualReportTotals($source, $filter, [
            ...$params,
            'month' => $previousMonth->format('Y-m-d'),
            'month_end' => $previousMonth->modify('last day of this month')->format('Y-m-d'),
        ], $contractAmount, $rentAmount);

        return [
            'periodMonth' => $params['month'],
            'contractAmount' => $totals['contract_amount'],
            'rent' => $totals['rent'],
            'difference' => bcsub($totals['rent'], $totals['contract_amount'], $this->amountScale($totals['rent'], $totals['contract_amount'])),
            'rentPosted' => (int) $totals['rent_posted'],
            'rentMissing' => (int) $totals['rent_missing'],
            'depositMissing' => (int) $totals['deposit_missing'],
            'utilityPosted' => (int) $totals['utility_posted'],
            'utilityMissing' => (int) $totals['utility_missing'],
            'previousRent' => $previous['rent'],
            'rentChangePercent' => $this->percentageChange($totals['rent'], $previous['rent']),
            'tenantAccruals' => $tenantAccruals,
        ];
    }

    private function accrualReportTotals(
        string $source,
        string $filter,
        array $params,
        string $contractAmount,
        string $rentAmount,
    ): array {
        $latestCorrection = self::LATEST_CORRECTION_JOIN;

        return $this->em->getConnection()->fetchAssociative(
            <<<SQL
                SELECT COUNT(*) AS total,
                       COALESCE(SUM($contractAmount), 0)::text AS contract_amount,
                       COALESCE(SUM($rentAmount), 0)::text AS rent
                $source
                $latestCorrection
                $filter
                SQL,
            $params,
        );
    }

    private function accrualReportSelection(AccrualReportQuery $input, User $actor): array
    {
        if (!$this->canViewFinancialReports($actor)) {
            throw new AccessDeniedHttpException('У вас нет прав для этого отчёта.');
        }

        $today = $this->today();
        $month = null === $input->periodMonth
            ? $today->modify('first day of this month')
            : new \DateTimeImmutable($input->periodMonth, $today->getTimezone());
        $monthEnd = $month->modify('last day of this month');
        $periodMonth = $month->format('Y-m-d');
        $accruals = $this->accrualMonthJoins(':month');
        $source = <<<SQL
            FROM contracts contract
            JOIN contract_types type ON type.id = contract.contract_type_id
            JOIN renters renter ON renter.id = contract.renter_id
            JOIN spaces space ON space.id = contract.space_id
            JOIN objects object ON object.id = space.object_id
            $accruals
            SQL;
        $filter = <<<'SQL'
            WHERE contract.is_signed AND NOT contract.is_deleted
                AND :today BETWEEN contract.contract_date AND LEAST(contract.expiry_date, contract.annulment_date)
                AND contract.contract_date <= :month_end AND LEAST(contract.expiry_date, contract.annulment_date) >= :month
            SQL;
        $params = ['today' => $today->format('Y-m-d'), 'month' => $periodMonth, 'month_end' => $monthEnd->format('Y-m-d')];
        if (null !== $input->renterId) {
            $filter .= ' AND renter.id = :renter_id';
            $params['renter_id'] = $input->renterId;
        }
        if (null !== $input->objectId) {
            $filter .= ' AND object.id = :object_id';
            $params['object_id'] = $input->objectId;
        }

        [$canAddRent, $canAddUtility, $utilityRequired] = $this->accrualMonthRules(':month', ':month_end');
        $utilityAccrued = "COALESCE(utility.utility_status <> 'cancelled', false)";
        if (ContractAccrualType::Utility === $input->accrualType) {
            $filter .= " AND $utilityRequired";
        }
        if ($input->noAccruals) {
            $filter .= match ($input->accrualType) {
                ContractAccrualType::Rent => ' AND a.id IS NULL',
                ContractAccrualType::Utility => " AND NOT $utilityAccrued",
                default => " AND a.id IS NULL AND NOT $utilityAccrued",
            };
        }

        $monthlyPayment = 'COALESCE(c.monthly_payment, a.monthly_payment, contract.monthly_payment)';
        $rentAmount = <<<SQL
            CASE WHEN contract.payment_period = 'month' THEN COALESCE(c.amount, a.amount)
                 ELSE (SELECT SUM(COALESCE(correction.amount, rent.amount))
                       FROM contract_accruals rent
                       LEFT JOIN LATERAL (
                           SELECT amount FROM contract_accruals_correction
                           WHERE contract_accrual_id = rent.id ORDER BY created_at DESC, id DESC LIMIT 1
                       ) correction ON true
                       WHERE rent.contract_id = contract.id AND rent.deleted_at IS NULL AND rent.period_month = a.period_month
                           AND NOT rent.is_security_deposit AND rent.utility_status IS NULL)
            END
            SQL;
        $restoreLabel = self::CORRECTION_LABELS['restore'];
        $recalculationLabel = self::CONTRACT_RECALCULATION_LABEL;
        $contractAmount = <<<SQL
            CASE
                WHEN contract.payment_period = 'month' AND NOT a.is_holiday
                    AND contract.contract_date >= a.period_month
                    AND (a.period_start > a.period_month OR a.period_end < CAST(:month_end AS date))
                    AND (c.id IS NULL OR c.comment IN ('$restoreLabel', '$recalculationLabel'))
                    AND $rentAmount < $monthlyPayment
                THEN $rentAmount
                ELSE $monthlyPayment
            END
            SQL;
        if ($input->discountOnly) {
            $filter .= " AND $rentAmount < $contractAmount";
        }

        return [$source, $filter, $params, $contractAmount, $rentAmount, $utilityRequired, $utilityAccrued, $canAddRent, $canAddUtility];
    }

    private function accrualMonthJoins(string $month): string
    {
        $accrualCreated = ContractHistoryAction::AccrualCreated->value;

        return <<<SQL
            LEFT JOIN LATERAL (
                SELECT rent.* FROM contract_accruals rent
                WHERE rent.contract_id = contract.id AND rent.deleted_at IS NULL AND NOT rent.is_security_deposit AND rent.utility_status IS NULL
                    AND rent.period_month = date_trunc(contract.payment_period, ($month)::timestamp)::date
                ORDER BY rent.is_holiday, rent.id
                LIMIT 1
            ) a ON true
            LEFT JOIN contract_accruals utility ON utility.contract_id = contract.id AND utility.period_month = $month
                AND utility.utility_status IS NOT NULL AND utility.deleted_at IS NULL
            LEFT JOIN LATERAL (
                SELECT version.utility_payment
                FROM contract_history_events event
                JOIN contracts_history version ON version.id = event.contract_id
                    AND (version.valid_from IS NULL OR version.valid_from <= event.occurred_at)
                    AND event.occurred_at < version.valid_to
                WHERE a.id IS NOT NULL AND utility.id IS NULL
                    AND event.contract_id = contract.id AND event.period_month = a.period_month
                    AND event.action = '$accrualCreated'
                ORDER BY event.occurred_at DESC, event.id DESC
                LIMIT 1
            ) posted_contract ON true
            SQL;
    }

    private function accrualMonthRules(string $month, string $monthEnd): array
    {
        $accountingStart = self::ACCOUNTING_START;
        $accrualMethods = implode("', '", array_column(ContractUtilityPayment::accrualMethods(), 'value'));
        $utilityRequired = "(contract.payment_period = 'month' AND (utility.id IS NOT NULL OR COALESCE(posted_contract.utility_payment, contract.utility_payment) IN ('$accrualMethods')))";
        $canAddRent = <<<SQL
            ((a.id IS NULL OR (contract.payment_period <> 'month' AND a.is_holiday))
                AND GREATEST(contract.contract_date, DATE '$accountingStart',
                    CASE WHEN contract.payment_period = 'month' THEN (date_trunc('month', contract.holiday_until::timestamp) + INTERVAL '1 month')::date
                         ELSE contract.holiday_until + 1 END,
                    $month)
                <= LEAST(contract.expiry_date, contract.annulment_date, $monthEnd))
            SQL;
        $utilityCreated = ContractHistoryAction::UtilityAccrualCreated->value;
        $utilityCancelled = ContractHistoryAction::UtilityAccrualCancelled->value;
        $utilityDeleted = ContractHistoryAction::UtilityAccrualDeleted->value;
        $canAddUtility = <<<SQL
            (utility.id IS NULL AND $utilityRequired AND $monthEnd >= DATE '$accountingStart'
                AND COALESCE((
                    SELECT event.action = '$utilityDeleted' FROM contract_history_events event
                    WHERE event.contract_id = contract.id AND event.period_month = $month
                        AND event.action IN ('$utilityCreated', '$utilityCancelled', '$utilityDeleted')
                    ORDER BY event.id DESC LIMIT 1
                ), TRUE))
            SQL;

        return [$canAddRent, $canAddUtility, $utilityRequired];
    }

    public function postMonthlyAccruals(): int
    {
        $date = $this->today();
        $today = $date->format('Y-m-d');
        $month = $date->modify('first day of this month');
        $periodMonth = $month->format('Y-m-d');
        if ($periodMonth < self::ACCOUNTING_START) {
            return 0;
        }

        $connection = $this->em->getConnection();
        $accruals = $this->accrualMonthJoins(':month');
        [$canAddRent, $canAddUtility] = $this->accrualMonthRules(':month', ':month_end');
        $corrections = self::LATEST_CORRECTION_JOIN;
        $contractIds = $connection->fetchFirstColumn(
            <<<SQL
                SELECT contract.id FROM contracts contract
                $accruals
                WHERE contract.is_signed AND NOT contract.is_deleted
                    AND contract.contract_date <= LEAST(contract.expiry_date, contract.annulment_date)
                    AND (
                        (:today BETWEEN contract.contract_date AND LEAST(contract.expiry_date, contract.annulment_date)
                            AND contract.security_payment > 0 AND NOT EXISTS (
                                SELECT 1 FROM contract_accruals a
                                $corrections
                                WHERE a.contract_id = contract.id AND a.is_security_deposit AND a.deleted_at IS NULL
                                    AND (COALESCE(c.amount, a.amount) >= contract.security_payment OR c.comment = :manual)
                            ))
                        OR (contract.payment_period = 'month' AND contract.contract_date <= :month_end
                            AND LEAST(contract.expiry_date, contract.annulment_date) >= :month
                            AND ($canAddRent OR $canAddUtility))
                        OR (contract.payment_period <> 'month' AND (a.id IS NULL OR a.is_holiday)
                            AND GREATEST(contract.contract_date, COALESCE(contract.holiday_until + 1, contract.contract_date),
                                         date_trunc(contract.payment_period, CAST(:month AS timestamp))::date)
                                <= LEAST(contract.expiry_date, contract.annulment_date,
                                         (date_trunc(contract.payment_period, CAST(:month AS timestamp))
                                          + CASE contract.payment_period WHEN 'quarter' THEN INTERVAL '3 months' ELSE INTERVAL '1 year' END
                                          - INTERVAL '1 day')::date))
                    )
                ORDER BY contract.id
                SQL,
            [
                'month' => $periodMonth,
                'month_end' => $month->modify('last day of this month')->format('Y-m-d'),
                'today' => $today,
                'manual' => self::CORRECTION_LABELS['manual'],
            ],
        );

        $count = 0;
        foreach ($contractIds as $contractId) {
            $count += $connection->transactional(function () use ($contractId, $month, $today): int {
                $contract = $this->em->find(Contract::class, (int) $contractId, LockMode::PESSIMISTIC_WRITE);

                if (null === $contract || !$contract->isSigned() || $contract->isDeleted()) {
                    return 0;
                }
                $deposit = $contract->getContractDate()->format('Y-m-d') <= $today && $today <= $contract->getEffectiveEnd()->format('Y-m-d')
                    && $this->compareAmounts($contract->getSecurityPayment(), '0') > 0
                    && $this->recalculateDeposit($contract, null);

                return (int) $deposit + $this->postMissingAccruals($contract, $month, null, scheduled: true);
            });
        }

        return $count;
    }

    private function canChargeDeposit(User $actor): bool
    {
        return $this->payments->canRecord($actor) || in_array(Role::Lawyer->value, $actor->getRoles(), true);
    }

    public function addDeposit(Contract $contract, User $actor): void
    {
        if (!$this->canChargeDeposit($actor)) {
            throw new AccessDeniedHttpException('У вас нет прав на начисление обеспечения.');
        }
        $this->em->getConnection()->transactional(function () use ($contract, $actor): void {
            $this->em->refresh($contract, LockMode::PESSIMISTIC_WRITE);
            if ($contract->isDeleted()) {
                throw new NotFoundHttpException('Договор не найден.');
            }
            if (!$contract->isSigned() || !$this->chargeSecurityDeposit($contract, $actor)) {
                throw new ConflictHttpException('Нужен подписанный договор с положительной суммой обеспечения без действующего начисления.');
            }
        });
    }

    public function deleteAccrual(Contract $contract, int $accrualId, User $actor): void
    {
        if (!$actor->isAdmin()) {
            throw new AccessDeniedHttpException('Удалять начисления может только администратор.');
        }

        $connection = $this->em->getConnection();
        $connection->transactional(function () use ($contract, $accrualId, $actor, $connection): void {
            $this->em->refresh($contract, LockMode::PESSIMISTIC_WRITE);
            $corrections = self::LATEST_CORRECTION_JOIN;
            $row = $connection->fetchAssociative(
                <<<SQL
                    SELECT a.period_month, a.is_security_deposit, a.utility_status, COALESCE(c.amount, a.amount)::text AS amount
                    FROM contract_accruals a
                    $corrections
                    WHERE a.contract_id = ? AND a.id = ? AND a.deleted_at IS NULL
                    FOR UPDATE OF a
                    SQL,
                [$contract->getId(), $accrualId],
            );
            if ($contract->isDeleted() || false === $row) {
                throw new NotFoundHttpException('Начисление не найдено.');
            }
            $status = null === $row['utility_status'] ? null : UtilityAccrualStatus::from($row['utility_status']);
            if (in_array($status, [UtilityAccrualStatus::Paid, UtilityAccrualStatus::Partial], true)
                || $this->payments->hasActivePayments($accrualId)) {
                throw new ConflictHttpException('Нельзя удалить начисление с оплатой или зачётом.');
            }

            $now = $this->clock->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()));
            $connection->update('contract_accruals', ['deleted_at' => $now->format('Y-m-d H:i:s.u')], ['id' => $accrualId]);
            $this->events->dispatch(new ContractHistoryEvent(
                $contract->getId(),
                null === $status ? ContractHistoryAction::AccrualDeleted : ContractHistoryAction::UtilityAccrualDeleted,
                $actor->getId(),
                $row['is_security_deposit'] ? null : $row['period_month'],
                $row['amount'],
            ));
        });
    }

    public function addAccrual(Contract $contract, string $periodMonth, User $actor, ?string $type = null): void
    {
        if (!$this->payments->canRecord($actor)) {
            throw new AccessDeniedHttpException('У вас нет прав для этого действия.');
        }
        $this->em->getConnection()->transactional(function () use ($contract, $periodMonth, $actor, $type): void {
            $this->em->refresh($contract, LockMode::PESSIMISTIC_WRITE);
            if ($contract->isDeleted()) {
                throw new NotFoundHttpException('Договор не найден.');
            }
            $month = new \DateTimeImmutable($periodMonth, new \DateTimeZone(self::TIME_ZONE));
            $count = $this->postMissingAccruals($contract, $month, $actor, scheduled: false, type: $type);
            if (0 === $count || ('both' === $type && 2 !== $count)) {
                throw new ConflictHttpException('Выбранное начисление недоступно за этот период. Обновите список начислений.');
            }
        });
    }

    /** Called with the contract locked. */
    private function postMissingAccruals(Contract $contract, \DateTimeImmutable $month, ?User $actor, bool $scheduled, ?string $type = null): int
    {
        $frequency = $contract->getPaymentPeriod();
        $month = $frequency->start($month);
        $periodMonth = $month->format('Y-m-d');
        $available = $this->accrualMonths($contract, $periodMonth)[0] ?? null;
        if (null === $available || (null !== $type && !in_array($type, $this->availableAccrualTypes($available), true))) {
            return 0;
        }

        $count = 0;
        if ('utility' !== $type && $available['can_add_rent']) {
            $rate = $this->missingRentRate($contract, $month, $scheduled);
            $period = $this->rentPeriod(
                $month,
                $this->rentStart($contract->getContractDate(), $contract->getHolidayUntil(), $frequency),
                $contract->getEffectiveEnd(),
                $rate,
                $frequency,
            );
            if (null !== $available['utility_status'] && UtilityAccrualStatus::Cancelled->value !== $available['utility_status']) {
                $period['amount'] = bcround($rate, 2);
            }
            $count += (int) $this->postRentAccrual($contract, $period, $actor, $this->paymentTermsAt($contract, $month));
        }

        if ('rent' !== $type && $available['can_add_utility']) {
            $count += (int) $this->postUtilityAccrual(
                $contract,
                $periodMonth,
                $available['period_start'],
                $available['period_end'],
                $available['is_holiday'],
                $actor,
            );
        }

        return $count;
    }

    /**
     * @param array{can_add_rent: bool, can_add_utility: bool} $month
     *
     * @return list<string>
     */
    private function availableAccrualTypes(array $month): array
    {
        return match (true) {
            $month['can_add_rent'] && $month['can_add_utility'] => ['rent', 'utility', 'both'],
            $month['can_add_rent'] => ['rent'],
            $month['can_add_utility'] => ['utility'],
            default => [],
        };
    }

    private function accrualPeriodOptions(Contract $contract): array
    {
        $periods = [];
        $byType = ['rent' => [], 'utility' => [], 'both' => []];
        foreach ($this->accrualMonths($contract) as $month) {
            $types = $this->availableAccrualTypes($month);
            if ([] === $types) {
                continue;
            }
            $periods[] = $month['month'];
            foreach ($types as $type) {
                $byType[$type][] = $month['month'];
            }
        }
        $options = ['availableAccrualPeriods' => $periods, 'accrualPeriodsByType' => $byType];
        if ([] === $periods) {
            return ['nextAccrualPeriod' => null, ...$options];
        }

        $latestRent = $this->em->getConnection()->fetchOne(
            'SELECT MAX(period_month) FROM contract_accruals WHERE contract_id = ? AND deleted_at IS NULL AND utility_status IS NULL AND NOT is_security_deposit',
            [$contract->getId()],
        );
        foreach ($periods as $period) {
            if (null === $latestRent || $period > $latestRent) {
                return ['nextAccrualPeriod' => $period, ...$options];
            }
        }

        return ['nextAccrualPeriod' => $periods[0], ...$options];
    }

    /**
     * @return list<array{
     *     month: string, utility_status: ?string, can_add_rent: bool, can_add_utility: bool,
     *     period_start: string, period_end: string, is_holiday: bool
     * }>
     */
    private function accrualMonths(Contract $contract, ?string $selectedMonth = null): array
    {
        $start = $contract->getContractDate();
        $end = $contract->getEffectiveEnd();
        if (!$contract->isSigned() || $contract->isDeleted() || $start > $end) {
            return [];
        }

        $frequency = $contract->getPaymentPeriod();
        $months = $frequency->months();
        $startOfAccounts = new \DateTimeImmutable(self::ACCOUNTING_START, $start->getTimezone());
        $first = $frequency->start(max($start, $startOfAccounts))->format('Y-m-d');
        $last = $frequency->start($end)->format('Y-m-d');
        if (null !== $selectedMonth && ($selectedMonth < $first || $selectedMonth > $last)) {
            return [];
        }

        $month = 'period.month::date';
        $monthEnd = "(period.month + make_interval(months => $months) - INTERVAL '1 day')::date";
        $accruals = $this->accrualMonthJoins($month);
        [$canAddRent, $canAddUtility] = $this->accrualMonthRules($month, $monthEnd);

        return $this->em->getConnection()->fetchAllAssociative(
            <<<SQL
                SELECT $month AS month, utility.utility_status,
                       $canAddRent AS can_add_rent, $canAddUtility AS can_add_utility,
                       COALESCE(a.period_start, GREATEST(contract.contract_date, $month)) AS period_start,
                       COALESCE(a.period_end, LEAST(contract.expiry_date, contract.annulment_date, $monthEnd)) AS period_end,
                       COALESCE(a.is_holiday, false) AS is_holiday
                FROM contracts contract
                CROSS JOIN generate_series(CAST(:first AS date)::timestamp, CAST(:last AS date)::timestamp, make_interval(months => $months)) period(month)
                $accruals
                WHERE contract.id = :contract_id
                ORDER BY period.month
                SQL,
            ['first' => $selectedMonth ?? $first, 'last' => $selectedMonth ?? $last, 'contract_id' => $contract->getId()],
        );
    }

    /** Called with the contract locked, in the same transaction as the change of terms. */
    public function recalculateRent(Contract $contract, ?User $actor, ?\DateTimeImmutable $previousEnd = null, bool $includeCurrentRate = false): void
    {
        if (!$contract->isSigned()) {
            return;
        }

        $connection = $this->em->getConnection();
        $frequency = $contract->getPaymentPeriod();
        $end = $contract->getEffectiveEnd();
        $currentPeriod = $frequency->start($this->today());
        $rateFrom = $includeCurrentRate ? $currentPeriod : $frequency->next($currentPeriod);
        $from = $rateFrom;
        if (null !== $previousEnd && $previousEnd != $end) {
            $this->adjustCreditDeadlineForLeaseEnd($contract, $previousEnd);
            if (ContractPaymentPeriod::Month !== $frequency) {
                $from = min($from, $frequency->start(min($previousEnd, $end)));
            }
        }
        $rows = $connection->fetchAllAssociative(
            <<<'SQL'
                SELECT a.id, a.period_month, a.monthly_payment::text AS base_rate, c.id AS correction_id, c.created_by_id,
                       COALESCE(c.period_start, a.period_start) AS period_start,
                       COALESCE(c.period_end, a.period_end) AS period_end,
                       COALESCE(c.monthly_payment, a.monthly_payment)::text AS monthly_payment,
                       COALESCE(c.amount, a.amount)::text AS amount
                FROM contract_accruals a
                LEFT JOIN LATERAL (
                    SELECT id, period_start, period_end, monthly_payment, amount, comment, created_by_id
                    FROM contract_accruals_correction
                    WHERE contract_accrual_id = a.id
                    ORDER BY created_at DESC, id DESC
                    LIMIT 1
                ) c ON true
                WHERE a.contract_id = ? AND a.deleted_at IS NULL AND a.period_month >= ? AND a.utility_status IS NULL
                    AND NOT a.is_security_deposit AND NOT a.is_holiday
                    AND (c.id IS NULL OR c.comment IN (?, ?))
                ORDER BY a.period_month
                SQL,
            [$contract->getId(), $from->format('Y-m-d'), self::CORRECTION_LABELS['restore'], self::CONTRACT_RECALCULATION_LABEL],
        );
        $start = $this->rentStart($contract->getContractDate(), $contract->getHolidayUntil(), $frequency);
        $previousBalance = null;
        foreach ($rows as $row) {
            $month = new \DateTimeImmutable($row['period_month'], $rateFrom->getTimezone());
            $rate = $month < $rateFrom ? $row['base_rate'] : $contract->getMonthlyPayment();
            if (max($start, $month) <= min($end, $frequency->next($month)->modify('-1 day'))) {
                $period = $this->rentPeriod($month, $start, $end, $rate, $frequency);
                $periodStart = $period['periodStart'];
                $periodEnd = $period['periodEnd'];
                $amount = $period['amount'];
            } else {
                // A shortened lease can leave payments on this period. Keep the row and its links.
                $periodStart = $row['period_start'];
                $periodEnd = $row['period_end'];
                $amount = '0.00';
            }

            $amountChanged = 0 !== $this->compareAmounts($amount, $row['amount']);
            if (!$amountChanged && 0 === $this->compareAmounts($rate, $row['monthly_payment'])
                && $periodStart === $row['period_start'] && $periodEnd === $row['period_end']) {
                continue;
            }

            if ($amountChanged) {
                $previousBalance ??= $this->payments->walletBalance($contract->getId());
            }
            $connection->update('contract_accruals', [
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'monthly_payment' => $rate,
                'amount' => $amount,
            ], ['id' => $row['id']]);
            if (null !== $row['correction_id']) {
                $connection->executeStatement(
                    'INSERT INTO contract_accruals_correction (contract_accrual_id, period_start, period_end, monthly_payment, amount, created_by_id, comment, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, clock_timestamp())',
                    [$row['id'], $periodStart, $periodEnd, $rate, $amount, $actor?->getId() ?? $row['created_by_id'], self::CONTRACT_RECALCULATION_LABEL],
                );
            }
            if ($amountChanged) {
                $this->events->dispatch(new ContractHistoryEvent(
                    $contract->getId(),
                    ContractHistoryAction::AccrualRecalculated,
                    $actor?->getId(),
                    $row['period_month'],
                    $amount,
                    $row['amount'],
                ));
            }
        }
        if (null !== $previousBalance) {
            $this->payments->distributeOverpayment($contract->getId(), $previousBalance);
        }
    }

    private function adjustCreditDeadlineForLeaseEnd(Contract $contract, \DateTimeImmutable $previousEnd): void
    {
        $zone = new \DateTimeZone(self::TIME_ZONE);
        $frequency = $contract->getPaymentPeriod();
        $leaseStart = new \DateTimeImmutable($contract->getContractDate()->format('Y-m-d'), $zone);
        $leaseEnd = new \DateTimeImmutable($contract->getEffectiveEnd()->format('Y-m-d'), $zone);
        $oldEnd = new \DateTimeImmutable($previousEnd->format('Y-m-d'), $zone);
        $oldPeriod = $frequency->start($oldEnd);
        $newPeriod = $frequency->start($leaseEnd);
        $periods = $oldPeriod == $newPeriod ? [$newPeriod] : [$oldPeriod, $newPeriod];
        foreach ($periods as $period) {
            $terms = $this->paymentTermsAt($contract, $period);
            if (ContractPaymentOrder::Credit !== $terms->order) {
                continue;
            }
            $oldDue = $terms->dueDate($period, $leaseStart, $oldEnd)->format('Y-m-d');
            $newDue = $terms->dueDate($period, $leaseStart, $leaseEnd)->format('Y-m-d');
            if ($oldDue !== $newDue) {
                $this->em->getConnection()->executeStatement(
                    'UPDATE contract_accruals SET payment_due_date = ? WHERE contract_id = ? AND deleted_at IS NULL AND period_month = ? AND payment_due_date = ? AND NOT is_security_deposit AND utility_status IS NULL',
                    [$newDue, $contract->getId(), $period->format('Y-m-d'), $oldDue],
                );
            }
        }
    }

    /** Called with the contract locked by the scheduler or the change of terms. */
    public function recalculateDeposit(Contract $contract, ?User $actor): bool
    {
        $corrections = self::LATEST_CORRECTION_JOIN;
        $deposit = $this->em->getConnection()->fetchAssociative(
            <<<SQL
                SELECT a.id, a.period_start, a.period_end, COALESCE(c.amount, a.amount)::text AS amount, c.comment
                FROM contract_accruals a
                $corrections
                WHERE a.contract_id = ? AND a.deleted_at IS NULL AND a.is_security_deposit
                SQL,
            [$contract->getId()],
        );
        if (false === $deposit) {
            return $this->chargeSecurityDeposit($contract, $actor);
        }

        $amount = $contract->getSecurityPayment();
        if (self::CORRECTION_LABELS['manual'] === $deposit['comment'] || $this->compareAmounts($deposit['amount'], $amount) >= 0) {
            return false;
        }

        $this->saveCorrection($deposit['id'], $deposit['period_start'], $deposit['period_end'], $amount, $amount, $actor, self::CONTRACT_RECALCULATION_LABEL, true);
        $this->events->dispatch(new ContractHistoryEvent(
            $contract->getId(),
            ContractHistoryAction::DepositRecalculated,
            $actor?->getId(),
            amount: $amount,
            previousAmount: $deposit['amount'],
        ));

        return true;
    }

    public function chargeSecurityDeposit(Contract $contract, ?User $actor): bool
    {
        if (!$contract->isSigned()) {
            throw new \LogicException('An unsigned contract cannot receive a security deposit charge.');
        }
        $amount = $contract->getSecurityPayment();
        if ($this->compareAmounts($amount, '0') <= 0) {
            return false;
        }
        if (!$this->payments->isDepositAvailable()) {
            throw new ConflictHttpException('Учёт обеспечительных платежей ожидает обновления базы данных.');
        }
        $now = $this->clock->now();
        $date = $now->setTimezone(new \DateTimeZone(self::TIME_ZONE));
        $day = $date->format('Y-m-d');
        $inserted = $this->em->getConnection()->executeStatement(
            'INSERT INTO contract_accruals (contract_id, period_month, period_start, period_end, monthly_payment, amount, is_security_deposit, created_at) VALUES (?, ?, ?, ?, ?, ?, TRUE, ?) ON CONFLICT DO NOTHING',
            [$contract->getId(), $date->format('Y-m-01'), $day, $day, $amount, $amount, $now->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s.u')],
        );
        if ($inserted > 0) {
            $this->events->dispatch(new ContractHistoryEvent($contract->getId(), ContractHistoryAction::DepositCharged, $actor?->getId(), amount: $amount));
        }

        return $inserted > 0;
    }

    public function walletBalance(Contract $contract): string
    {
        return $this->payments->walletBalance($contract->getId());
    }

    public function securityBalanceAt(Contract $contract, ?\DateTimeImmutable $at = null): ?array
    {
        $balance = $this->payments->securityBalanceAt($contract->getId(), $at);

        return null === $at ? $this->presentSecurityBalance($contract, $balance) : $balance;
    }

    private function presentSecurityBalance(Contract $contract, ?array $balance): ?array
    {
        if (null !== $balance) {
            return [...$balance, 'missing' => false];
        }
        if (!$contract->isSigned() || $contract->isDeleted() || $this->compareAmounts($contract->getSecurityPayment(), '0') <= 0) {
            return null;
        }

        return [
            'contract_id' => $contract->getId(),
            'missing' => true,
            'charged' => '0',
            'debt' => $contract->getSecurityPayment(),
            'available' => '0',
            'received' => '0',
            'credited' => '0',
        ];
    }

    public function creditSecurityDeposit(Contract $contract, int $accrualId, User $actor): string
    {
        if (!$this->payments->canRecord($actor)) {
            throw new AccessDeniedHttpException('У вас нет прав для этого действия.');
        }

        return $this->withLockedAccrual($contract, $accrualId, function (array $accrual) use ($contract, $actor): string {
            if ($accrual['is_security_deposit']) {
                throw new InputException('accrual', 'Зачёт доступен для начисления аренды.');
            }

            return $this->payments->creditDeposit($contract->getId(), $accrual, $actor);
        });
    }

    public function objectFinances(int $objectId): array
    {
        $first = $this->today()->modify('first day of this month')->modify('-11 months');
        $end = $first->modify('+13 months');
        $cashOnly = $this->payments->isDepositAvailable() ? 'AND NOT p.is_deposit_credit' : '';
        if ($this->payments->isWalletAvailable()) {
            $cashOnly .= ' AND NOT p.is_wallet_credit';
        }
        $payments = $this->payments->isAvailable() ? <<<SQL
            SELECT date_trunc('month', p.payment_date)::date AS period_month, SUM(p.amount) AS amount
            FROM contract_payments p
            JOIN object_contracts c ON c.id = p.contract_id
            CROSS JOIN bounds
            WHERE NOT p.is_deleted $cashOnly AND p.payment_date >= bounds.first_month AND p.payment_date < bounds.end_month
            GROUP BY 1
            SQL : 'SELECT NULL::date AS period_month, 0::numeric AS amount WHERE FALSE';

        $periods = $this->em->getConnection()->fetchAllAssociative(
            <<<SQL
                WITH bounds AS (
                    SELECT ?::date AS first_month, ?::date AS end_month
                ), months AS (
                    SELECT generate_series(first_month, end_month - INTERVAL '1 month', INTERVAL '1 month')::date AS period_month
                    FROM bounds
                ), object_contracts AS (
                    SELECT c.id FROM contracts c
                    JOIN spaces s ON s.id = c.space_id
                    WHERE s.object_id = ? AND NOT c.is_deleted
                ), accrued AS (
                    SELECT a.period_month, SUM(COALESCE(correction.amount, a.amount)) AS amount
                    FROM contract_accruals a
                    JOIN object_contracts c ON c.id = a.contract_id
                    JOIN months ON months.period_month = a.period_month
                    LEFT JOIN LATERAL (
                        SELECT amount FROM contract_accruals_correction
                        WHERE contract_accrual_id = a.id
                        ORDER BY created_at DESC, id DESC
                        LIMIT 1
                    ) correction ON TRUE
                    WHERE a.deleted_at IS NULL
                    GROUP BY a.period_month
                ), paid AS (
                    $payments
                )
                SELECT months.period_month AS "periodMonth",
                       COALESCE(accrued.amount, 0)::text AS accrued,
                       COALESCE(paid.amount, 0)::text AS paid
                FROM months
                LEFT JOIN accrued ON accrued.period_month = months.period_month
                LEFT JOIN paid ON paid.period_month = months.period_month
                ORDER BY months.period_month
                SQL,
            [$first->format('Y-m-d'), $end->format('Y-m-d'), $objectId],
        );

        return ['periods' => $periods];
    }

    public function markUtilityAccrual(Contract $contract, int $accrualId, UtilityAccrualStatus $target, User $actor): void
    {
        $allowed = UtilityAccrualStatus::Cancelled === $target
            ? $this->canCorrect($actor)
            : $this->payments->canRecord($actor);
        if (!$allowed) {
            throw new AccessDeniedHttpException('У вас нет прав для этого действия.');
        }
        $event = match ($target) {
            UtilityAccrualStatus::Paid => ContractHistoryAction::UtilityFullPayment,
            UtilityAccrualStatus::Partial => ContractHistoryAction::UtilityPartialPayment,
            UtilityAccrualStatus::Cancelled => ContractHistoryAction::UtilityAccrualCancelled,
            UtilityAccrualStatus::Unpaid => throw new \LogicException('Unpaid is the initial utility accrual status.'),
        };
        $connection = $this->em->getConnection();
        $connection->transactional(function () use ($connection, $contract, $accrualId, $target, $actor, $event): void {
            $row = $connection->fetchAssociative(
                'SELECT a.period_month, a.utility_status FROM contract_accruals a JOIN contracts c ON c.id = a.contract_id
                 WHERE a.id = ? AND a.contract_id = ? AND a.deleted_at IS NULL AND a.utility_status IS NOT NULL AND NOT c.is_deleted FOR UPDATE OF c, a',
                [$accrualId, $contract->getId()],
            );
            if (false === $row) {
                throw new NotFoundHttpException('Начисление коммуналки не найдено.');
            }
            $current = UtilityAccrualStatus::from($row['utility_status']);
            if ($current === $target) {
                return;
            }
            if (UtilityAccrualStatus::Unpaid !== $current && !(UtilityAccrualStatus::Partial === $current && UtilityAccrualStatus::Paid === $target)) {
                throw new ConflictHttpException('Действие недоступно при текущем статусе коммуналки. Обновите список начислений.');
            }
            $connection->update('contract_accruals', ['utility_status' => $target->value], ['id' => $accrualId]);
            $this->events->dispatch(new ContractHistoryEvent($contract->getId(), $event, $actor->getId(), $row['period_month']));
        });
    }

    public function recordPayment(Contract $contract, int $accrualId, ContractPaymentInput $input, User $actor): string
    {
        if (!$this->payments->canRecord($actor)) {
            throw new AccessDeniedHttpException('У вас нет прав для этого действия.');
        }

        return $this->withLockedAccrual(
            $contract,
            $accrualId,
            fn (array $accrual): string => $this->payments->record($contract->getId(), $accrual, $input, $actor),
        );
    }

    public function deletePayment(Contract $contract, int $accrualId, int $paymentId, User $actor): void
    {
        if (!$this->payments->canRecord($actor)) {
            throw new AccessDeniedHttpException('У вас нет прав для этого действия.');
        }

        $this->withLockedAccrual($contract, $accrualId, function () use ($contract, $accrualId, $paymentId, $actor): void {
            $this->payments->delete($contract->getId(), $accrualId, $paymentId, $actor);
        });
    }

    public function deleteAllPayments(Contract $contract, int $accrualId, array $paymentIds, User $actor): void
    {
        if (!$this->payments->canRecord($actor)) {
            throw new AccessDeniedHttpException('У вас нет прав для этого действия.');
        }

        $this->withLockedAccrual($contract, $accrualId, function () use ($contract, $accrualId, $paymentIds, $actor): void {
            $this->payments->deleteAll($contract->getId(), $accrualId, $paymentIds, $actor);
        });
    }

    public function correct(Contract $contract, int $accrualId, ContractAccrualCorrectionInput $input, User $actor): void
    {
        $manual = 'manual' === $input->type;
        if ($manual && !$actor->isAdmin()) {
            throw new AccessDeniedHttpException('Только администратор может изменить сумму начисления.');
        }
        $restoring = 'restore' === $input->type;
        $canCorrect = $this->canCorrect($actor);

        $this->withLockedAccrual($contract, $accrualId, function (array $accrual) use ($contract, $input, $actor, $restoring, $canCorrect, $manual): void {
            if (!$canCorrect && !$this->canCorrectHoliday($actor, $accrual, $this->today()->format('Y-m-d'))) {
                throw new AccessDeniedHttpException('У вас нет прав для этого действия.');
            }
            if (!$manual && $accrual['is_security_deposit']) {
                throw new InputException('accrual', 'Скидка применяется к арендному начислению.');
            }
            if ('discount' === $input->type && $this->payments->hasActivePayments((int) $accrual['id'])) {
                throw new ConflictHttpException('Скидка доступна только без активных оплат. Сначала удалите все оплаты и зачёты по этому начислению.');
            }
            if (0 !== $this->compareAmounts($input->expectedAmount, $accrual['amount'])) {
                throw new ConflictHttpException('Начисление уже изменилось. Обновите список начислений.');
            }

            $amount = $input->amount;
            $periodStart = $accrual['period_start'];
            $periodEnd = $accrual['period_end'];
            $monthlyPayment = $accrual['monthly_payment'];
            if ($restoring) {
                if (null === $this->adjustment($accrual['correction_comment']) || $input->expectedCorrectionId !== (int) $accrual['correction_id']) {
                    throw new ConflictHttpException('Скидка или каникулы уже изменились. Обновите список начислений.');
                }
                $full = $this->fullAccrual($contract->getId(), $accrual);
                if (0 !== $this->compareAmounts($amount, $full['amount'])) {
                    throw new ConflictHttpException('Полная сумма изменилась. Обновите список начислений.');
                }
                $amount = $full['amount'];
                $periodStart = $accrual['base_start'];
                $periodEnd = $accrual['base_end'];
                $monthlyPayment = $full['monthlyPayment'];
            } else {
                if (!$manual && $this->compareAmounts($amount, $accrual['amount']) > 0) {
                    throw new InputException('amount', 'Сумма не может быть больше действующего начисления.');
                }
                if (0 === $this->compareAmounts($amount, $accrual['amount'])) {
                    return;
                }
            }

            $previousBalance = $accrual['is_security_deposit'] ? null : $this->payments->walletBalance($contract->getId());
            $this->saveCorrection($accrual['id'], $periodStart, $periodEnd, $monthlyPayment, $amount, $actor, self::CORRECTION_LABELS[$input->type], $accrual['is_security_deposit']);
            $type = match ($input->type) {
                'manual' => ContractHistoryAction::AccrualCorrected,
                'discount' => ContractHistoryAction::DiscountApplied,
                'restore' => ContractHistoryAction::AccrualRestored,
            };
            $this->events->dispatch(new ContractHistoryEvent(
                $contract->getId(),
                $type,
                $actor->getId(),
                $accrual['is_security_deposit'] ? null : $accrual['period_month'],
                $amount,
                $accrual['amount'],
            ));
            if (null !== $previousBalance) {
                $this->payments->distributeOverpayment($contract->getId(), $previousBalance);
            }
        });
    }

    private function saveCorrection(int $id, string $start, string $end, string $rate, string $amount, ?User $actor, string $label, bool $deposit): void
    {
        // Deposit snapshots use the same clock as receipts and credits.
        $at = $deposit ? $this->clock->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s.u') : null;
        $this->em->getConnection()->executeStatement(
            'INSERT INTO contract_accruals_correction (contract_accrual_id, period_start, period_end, monthly_payment, amount, created_by_id, comment, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, COALESCE(?::timestamp, clock_timestamp()::timestamp))',
            [$id, $start, $end, $rate, $amount, $actor?->getId(), $label, $at],
        );
    }

    private function adjustment(?string $label): ?string
    {
        return match ($label) {
            self::CORRECTION_LABELS['discount'] => 'discount',
            self::LEGACY_HOLIDAY_LABEL => 'holiday',
            default => null,
        };
    }

    private function fullAccrual(int $contractId, array $accrual): array
    {
        if ($accrual['is_holiday'] ?? false) {
            return ['amount' => $accrual['base_amount'], 'monthlyPayment' => $accrual['base_rate']];
        }

        $period = new \DateTimeImmutable($accrual['period_month'], new \DateTimeZone(self::TIME_ZONE));
        $monthlyPayment = $this->monthlyRateAt($contractId, $period, $accrual['base_rate']);
        $start = new \DateTimeImmutable($accrual['base_start'], $period->getTimezone());
        $end = new \DateTimeImmutable($accrual['base_end'], $period->getTimezone());

        $next = $period->modify(sprintf('+%d months', $accrual['billing_months']));

        return ['amount' => $this->periodAmount($start, $end, $monthlyPayment, (int) $period->diff($next)->days), 'monthlyPayment' => $monthlyPayment];
    }

    private function paymentTermsAt(Contract $contract, \DateTimeImmutable $period): ContractPaymentTerms
    {
        if ($period >= $contract->getPaymentPeriod()->start($this->today())) {
            return $contract->getPaymentTerms();
        }
        $version = $this->history->stateAt(Contract::class, $contract->getId(), $period);
        if (!$version || !$version['is_signed']) {
            return $contract->getPaymentTerms();
        }

        return new ContractPaymentTerms(
            ContractPaymentOrder::from($version['payment_order']),
            $contract->getPaymentPeriod(),
            null === $version['payment_due_day'] ? null : (int) $version['payment_due_day'],
        );
    }

    private function missingRentRate(Contract $contract, \DateTimeImmutable $month, bool $scheduled): string
    {
        $frequency = $contract->getPaymentPeriod();
        $rate = $contract->getMonthlyPayment();
        if ($month->format('Y-m-d') === $frequency->start($this->today())->format('Y-m-d')) {
            $previousRate = $this->em->getConnection()->fetchOne(
                <<<'SQL'
                    SELECT monthly_payment::text FROM contract_accruals
                    WHERE contract_id = ? AND period_month = ? AND deleted_at IS NOT NULL
                        AND NOT is_security_deposit AND NOT is_holiday AND utility_status IS NULL
                    ORDER BY deleted_at DESC, id DESC LIMIT 1
                    SQL,
                [$contract->getId(), $month->format('Y-m-d')],
            );
            if (false !== $previousRate) {
                // Amendments also apply while a row is missing. An indexation takes effect next period.
                $indexation = $contract->getLastIndexationDate();
                if (null === $indexation || $indexation->format('Y-m-d') < $month->format('Y-m-d')) {
                    return $rate;
                }

                return $previousRate;
            }
        }

        return $scheduled || ContractPaymentPeriod::Month !== $frequency
            ? $this->monthlyRateAt($contract->getId(), $month, $rate)
            : $rate;
    }

    private function monthlyRateAt(int $contractId, \DateTimeImmutable $month, string $fallback): string
    {
        $version = $this->history->stateAt(Contract::class, $contractId, $month);

        // A late signature may leave no signed version on the first day of the month.
        return ($version['is_signed'] ?? false) ? (string) $version['monthly_payment'] : $fallback;
    }

    private function discount(string $previous, string $amount): array
    {
        $difference = bcsub($previous, $amount, $this->amountScale($previous, $amount));

        return [
            'amount' => $difference,
            'percent' => 0 === $this->compareAmounts($previous, '0')
                ? '0'
                : bcround(bcdiv(bcmul($difference, '100', $this->amountScale($difference, '100')), $previous, 7), 6),
        ];
    }

    private function canViewFinancialReports(User $actor): bool
    {
        return $actor->isSuperAdmin() || in_array(Role::Director->value, $actor->getRoles(), true)
            || in_array(Role::Accountant->value, $actor->getRoles(), true);
    }

    private function canCorrect(User $actor): bool
    {
        return $actor->isAdmin() || in_array(Role::Director->value, $actor->getRoles(), true);
    }

    private function canCorrectHoliday(User $actor, array $accrual, string $today): bool
    {
        return ($accrual['is_holiday'] ?? false)
            && null !== $accrual['holiday_until']
            && $today <= $accrual['holiday_until']
            && in_array(Role::Lawyer->value, $actor->getRoles(), true);
    }

    private function compareAmounts(string $left, string $right): int
    {
        return bccomp($left, $right, $this->amountScale($left, $right));
    }

    private function percentageChange(string $current, string $previous): ?string
    {
        $scale = $this->amountScale($current, $previous);

        return bccomp($previous, '0', $scale) > 0
            ? bcdiv(bcmul(bcsub($current, $previous, $scale), '100', $scale), $previous, 4)
            : null;
    }

    private function amountScale(string $left, string $right): int
    {
        return max(0, strlen(strstr($left, '.') ?: '') - 1, strlen(strstr($right, '.') ?: '') - 1);
    }

    private function withLockedAccrual(Contract $contract, int $accrualId, callable $action): mixed
    {
        $connection = $this->em->getConnection();

        return $connection->transactional(function () use ($connection, $contract, $accrualId, $action): mixed {
            $contractId = $contract->getId();
            if (false === $connection->fetchOne('SELECT id FROM contracts WHERE id = ? AND NOT is_deleted FOR UPDATE', [$contractId])) {
                throw new NotFoundHttpException('Договор не найден.');
            }
            $depositFlag = $this->payments->isDepositAvailable() ? 'a.is_security_deposit' : 'FALSE';
            $accrual = $connection->fetchAssociative(
                <<<SQL
                    SELECT a.id, a.period_month, a.period_start AS base_start, a.period_end AS base_end,
                           a.is_holiday, a.billing_months, a.amount::text AS base_amount, contract.holiday_until,
                           $depositFlag AS is_security_deposit,
                           a.monthly_payment::text AS base_rate, COALESCE(c.amount, a.amount)::text AS amount,
                           c.id AS correction_id, c.comment AS correction_comment,
                           COALESCE(c.period_start, a.period_start) AS period_start,
                           COALESCE(c.period_end, a.period_end) AS period_end,
                           COALESCE(c.monthly_payment, a.monthly_payment)::text AS monthly_payment
                    FROM contract_accruals a
                    JOIN contracts contract ON contract.id = a.contract_id
                    LEFT JOIN LATERAL (
                        SELECT id, amount, period_start, period_end, monthly_payment, comment
                        FROM contract_accruals_correction
                        WHERE contract_accrual_id = a.id
                        ORDER BY created_at DESC, id DESC
                        LIMIT 1
                    ) c ON true
                    WHERE a.contract_id = ? AND a.id = ? AND a.deleted_at IS NULL AND a.utility_status IS NULL
                    SQL,
                [$contractId, $accrualId],
            );
            if (false === $accrual) {
                throw new NotFoundHttpException('Начисление не найдено.');
            }

            return $action($accrual);
        });
    }

    public function plan(
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        string $monthlyPayment,
        ?\DateTimeImmutable $holidayUntil = null,
        bool $includeHolidayPeriods = true,
        ContractPaymentTerms $terms = new ContractPaymentTerms(),
    ): array
    {
        $today = $this->today();
        $start = new \DateTimeImmutable($start->format('Y-m-d'), $today->getTimezone());
        $end = new \DateTimeImmutable($end->format('Y-m-d'), $today->getTimezone());
        $holidayUntil = null === $holidayUntil ? null : new \DateTimeImmutable($holidayUntil->format('Y-m-d'), $today->getTimezone());
        $frequency = $terms->period;
        $periods = null !== $holidayUntil && $includeHolidayPeriods
            ? $this->holidayPeriods($start, $holidayUntil, $monthlyPayment, $frequency)
            : [];
        $rentStart = $this->rentStart($start, $holidayUntil, $frequency);
        $lastPeriod = $frequency->start($today);
        $total = '0.00';

        for ($period = $frequency->start($rentStart); $period <= $lastPeriod && max($rentStart, $period) <= $end; $period = $frequency->next($period)) {
            $periods[] = $this->rentPeriod($period, $rentStart, $end, $monthlyPayment, $frequency);
        }
        foreach ($periods as $period) {
            $total = bcadd($total, $period['amount'], 2);
        }

        return ['asOf' => $today->format('Y-m-d'), 'monthCount' => count($periods), 'totalAmount' => $total, 'periods' => $periods];
    }

    private function rentStart(\DateTimeImmutable $start, ?\DateTimeImmutable $holidayUntil, ContractPaymentPeriod $frequency = ContractPaymentPeriod::Month): \DateTimeImmutable
    {
        if (null !== $holidayUntil) {
            $start = max($start, $holidayUntil->modify(ContractPaymentPeriod::Month === $frequency ? 'first day of next month' : '+1 day'));
        }

        return max($start, new \DateTimeImmutable(self::ACCOUNTING_START, $start->getTimezone()));
    }

    private function rentPeriod(
        \DateTimeImmutable $period,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        string $rate,
        ContractPaymentPeriod $frequency = ContractPaymentPeriod::Month,
    ): array {
        $zone = $period->getTimezone();
        $next = $frequency->next($period);
        $periodStart = max(new \DateTimeImmutable($start->format('Y-m-d'), $zone), $period);
        $periodEnd = min(new \DateTimeImmutable($end->format('Y-m-d'), $zone), $next->modify('-1 day'));

        return [
            'periodMonth' => $period->format('Y-m-d'),
            'periodStart' => $periodStart->format('Y-m-d'),
            'periodEnd' => $periodEnd->format('Y-m-d'),
            'monthlyPayment' => $rate,
            'amount' => $this->periodAmount($periodStart, $periodEnd, $rate, (int) $period->diff($next)->days),
            'isHoliday' => false,
        ];
    }

    public function holidayPeriods(\DateTimeImmutable $start, \DateTimeImmutable $holidayUntil, string $monthlyPayment, ContractPaymentPeriod $frequency = ContractPaymentPeriod::Month): array
    {
        if (ContractPaymentPeriod::Month !== $frequency) {
            $periods = [];
            for ($period = $frequency->start($start); $period <= $holidayUntil; $period = $frequency->next($period)) {
                $charge = $this->rentPeriod($period, $start, $holidayUntil, $monthlyPayment, $frequency);
                $periods[] = [...$charge, 'isHoliday' => true];
            }

            return $periods;
        }

        $firstMonth = $start->modify('first day of this month');
        $lastMonth = $holidayUntil->modify('first day of this month');
        $duration = $firstMonth->diff($lastMonth);
        $length = $duration->y * 12 + $duration->m + 1;
        $totalCents = bcmul(bcround($monthlyPayment, 2), '100', 0);
        $share = bcdiv($totalCents, (string) $length, 0);
        $remainder = (int) bcmod($totalCents, (string) $length, 0);
        $periods = [];

        for ($month = $firstMonth, $index = 0; $month <= $lastMonth; $month = $month->modify('+1 month'), ++$index) {
            $cents = bcadd($share, $index < $remainder ? '1' : '0', 0);
            $periods[] = [
                'periodMonth' => $month->format('Y-m-d'),
                'periodStart' => max($start, $month)->format('Y-m-d'),
                'periodEnd' => min($holidayUntil, $month->modify('last day of this month'))->format('Y-m-d'),
                'monthlyPayment' => $monthlyPayment,
                'amount' => bcdiv($cents, '100', 2),
                'isHoliday' => true,
            ];
        }

        return $periods;
    }

    private function periodAmount(\DateTimeImmutable $start, \DateTimeImmutable $end, string $monthlyPayment, ?int $billingDays = null): string
    {
        $days = (int) $start->diff($end)->days + 1;
        $fraction = str_contains($monthlyPayment, '.') ? strlen(explode('.', $monthlyPayment, 2)[1]) : 0;
        $numerator = bcmul(str_replace('.', '', $monthlyPayment), (string) ($days * 100), 0);
        $denominator = bcmul('1'.str_repeat('0', $fraction), (string) ($billingDays ?? $start->format('t')), 0);
        $cents = bcdiv(bcadd(bcmul($numerator, '2', 0), $denominator, 0), bcmul($denominator, '2', 0), 0);

        return bcdiv($cents, '100', 2);
    }

    /** Called inside the contract transaction, after the record is flushed. */
    public function postPlannedAccruals(Contract $contract, array $periods, ?User $actor = null): void
    {
        foreach ($periods as $period) {
            if (!$contract->isSigned() && !$period['isHoliday']) {
                throw new \LogicException('An unsigned contract can receive only holiday accruals.');
            }
            if ($this->postRentAccrual($contract, $period, $actor, $contract->getPaymentTerms(), $this->today())
                && ContractPaymentPeriod::Month === $contract->getPaymentPeriod() && $contract->getUtilityPayment()->requiresAccrual()) {
                $this->postUtilityAccrual(
                    $contract,
                    $period['periodMonth'],
                    $period['periodStart'],
                    $period['periodEnd'],
                    $period['isHoliday'],
                    $actor,
                );
            }
        }
    }

    /** Called with the signed contract locked, after the new terms are flushed. */
    public function refreshOpenPaymentDeadlines(Contract $contract): void
    {
        $connection = $this->em->getConnection();
        $terms = $contract->getPaymentTerms();
        $corrections = self::LATEST_CORRECTION_JOIN;
        $payments = self::ACTIVE_PAYMENTS_JOIN;
        $rows = $connection->fetchAllAssociative(
            <<<SQL
                SELECT a.id, a.period_month, a.payment_due_date
                FROM contract_accruals a
                $corrections
                $payments
                WHERE a.contract_id = ? AND a.deleted_at IS NULL AND a.period_month >= ?
                    AND NOT a.is_security_deposit AND a.utility_status IS NULL
                    AND COALESCE(c.amount, a.amount) > COALESCE(paid.amount, 0)
                SQL,
            [$contract->getId(), $terms->period->start($this->today())->format('Y-m-d')],
        );
        if ([] === $rows) {
            return;
        }

        $signedDay = $this->firstSignedDay($contract);
        foreach ($rows as $row) {
            $deadline = $this->rentalDueDate($contract, $row['period_month'], $terms, $signedDay)->format('Y-m-d');
            if ($deadline !== $row['payment_due_date']) {
                $connection->update('contract_accruals', ['payment_due_date' => $deadline], ['id' => $row['id']]);
            }
        }
    }

    private function firstSignedDay(Contract $contract): ?\DateTimeImmutable
    {
        $signedAt = $this->em->getConnection()->fetchOne(
            'SELECT MIN(valid_from) FROM (SELECT valid_from FROM contracts_history WHERE id = ? AND is_signed UNION ALL SELECT valid_from FROM contracts WHERE id = ? AND is_signed) versions',
            [$contract->getId(), $contract->getId()],
        );

        return null === $signedAt || false === $signedAt ? null : (new \DateTimeImmutable($signedAt, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone(self::TIME_ZONE))->setTime(0, 0);
    }

    /** First signature finalizes the due dates of holiday charges prepared in the draft. */
    public function finalizeHolidayDueDates(Contract $contract): void
    {
        $connection = $this->em->getConnection();
        $holidays = $connection->fetchAllAssociative(
            'SELECT id, period_month FROM contract_accruals WHERE contract_id = ? AND deleted_at IS NULL AND is_holiday AND utility_status IS NULL',
            [$contract->getId()],
        );
        $terms = $contract->getPaymentTerms();
        $signedAt = $this->today();
        foreach ($holidays as $holiday) {
            $deadline = $this->rentalDueDate($contract, $holiday['period_month'], $terms, $signedAt);
            $connection->update('contract_accruals', ['payment_due_date' => $deadline->format('Y-m-d')], ['id' => $holiday['id']]);
        }
    }

    private function rentalDueDate(Contract $contract, string $period, ContractPaymentTerms $terms, ?\DateTimeImmutable $signedAt = null): \DateTimeImmutable
    {
        $zone = new \DateTimeZone(self::TIME_ZONE);

        return $terms->dueDate(
            new \DateTimeImmutable($period, $zone),
            new \DateTimeImmutable($contract->getContractDate()->format('Y-m-d'), $zone),
            new \DateTimeImmutable($contract->getEffectiveEnd()->format('Y-m-d'), $zone),
            $signedAt,
        );
    }

    private function postRentAccrual(
        Contract $contract,
        array $period,
        ?User $actor,
        ContractPaymentTerms $terms,
        ?\DateTimeImmutable $signedAt = null,
    ): bool {
        $due = $this->rentalDueDate($contract, $period['periodMonth'], $terms, $signedAt);
        $accrualId = $this->em->getConnection()->fetchOne(
            'INSERT INTO contract_accruals (contract_id, period_month, period_start, period_end, monthly_payment, amount, is_holiday, payment_due_date, billing_months) VALUES (?, ?, ?, ?, ?, ?, ?::boolean, ?, ?) ON CONFLICT DO NOTHING RETURNING id',
            [$contract->getId(), $period['periodMonth'], $period['periodStart'], $period['periodEnd'], $period['monthlyPayment'], $period['amount'], $period['isHoliday'] ? 'true' : 'false', $due->format('Y-m-d'), $terms->period->months()],
        );
        if (false !== $accrualId) {
            $this->events->dispatch(new ContractHistoryEvent(
                $contract->getId(),
                ContractHistoryAction::AccrualCreated,
                $actor?->getId(),
                $period['periodMonth'],
                $period['amount'],
            ));
            $this->payments->applyWallet($contract->getId(), (int) $accrualId, $period['periodMonth'], $period['amount']);
        }

        return false !== $accrualId;
    }

    private function postUtilityAccrual(
        Contract $contract,
        string $periodMonth,
        string $periodStart,
        string $periodEnd,
        bool $isHoliday,
        ?User $actor,
    ): bool {
        $inserted = $this->em->getConnection()->executeStatement(
            'INSERT INTO contract_accruals (contract_id, period_month, period_start, period_end, is_holiday, utility_status) VALUES (?, ?, ?, ?, ?::boolean, ?) ON CONFLICT DO NOTHING',
            [$contract->getId(), $periodMonth, $periodStart, $periodEnd, $isHoliday ? 'true' : 'false', UtilityAccrualStatus::Unpaid->value],
        );
        if ($inserted > 0) {
            $this->events->dispatch(new ContractHistoryEvent(
                $contract->getId(),
                ContractHistoryAction::UtilityAccrualCreated,
                $actor?->getId(),
                $periodMonth,
            ));
        }

        return $inserted > 0;
    }
}
