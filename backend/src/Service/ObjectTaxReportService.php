<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ObjectTaxBalance;
use App\Dto\ObjectTaxReportQuery;
use App\Dto\ObjectTaxReportSummary;
use App\Entity\ObjectTax;

final readonly class ObjectTaxReportService
{
    public function __construct(
        private ObjectTaxService $assignments,
        private ObjectTaxAccrualService $accruals,
        private ObjectTaxPaymentService $payments,
    ) {
    }

    public function summarize(ObjectTaxReportQuery $query): ObjectTaxReportSummary
    {
        $assignments = array_values(array_filter(
            $this->assignments->list(),
            static fn (ObjectTax $row): bool => (null === $query->objectId || $row->object->getId() === $query->objectId)
                && (null === $query->taxId || $row->tax->id === $query->taxId)
                && (null === $query->contractorId || $row->contractor->getId() === $query->contractorId),
        ));
        $accruals = $this->accruals->byObjectTax($assignments);
        $payments = $this->payments->byAccrual(array_merge(...array_values($accruals)));
        $today = $this->payments->today();
        $includesUnaccrued = $query->noAccruals || $query->unpaidOrUnaccrued;
        $accrued = $paid = $outstanding = $overdue = '0.00';
        $missing = 0;
        $months = $objectDebts = $objectAccruals = [];

        foreach ($assignments as $assignment) {
            $saved = $accruals[$assignment->id] ?? [];
            $object = $assignment->object;
            $id = $object->getId();
            $name = $object->getName();
            $currentPeriodStart = $assignment->tax->period->calendarPeriod()->start($today);
            foreach ($this->accruals->periods($assignment, $saved, $today) as $period) {
                if (null !== $query->year && (int) $period->periodStart->format('Y') !== $query->year) {
                    continue;
                }

                $accrual = $period->accrual;
                if (null === $accrual) {
                    if ($includesUnaccrued && (null === $query->status || 'notAccrued' === $query->status)
                        && $period->expectedOn <= $today) {
                        ++$missing;
                    }

                    continue;
                }

                if ($query->noAccruals) {
                    continue;
                }

                $balance = $this->payments->balance($accrual, $payments[$accrual->id] ?? [], $today);

                $status = $this->payments->status($accrual, $balance, $today);
                if (!$this->matchesStatus($query->status, $status, $balance)) {
                    continue;
                }

                $accrued = bcadd($accrued, $accrual->amount, 2);
                $paid = bcadd($paid, $balance->paidAmount, 2);
                $outstanding = bcadd($outstanding, $balance->outstandingAmount, 2);
                $month = $period->periodStart->format('Y-m-01');
                $monthly = $months[$month] ?? ['month' => $month, 'accrued' => '0.00', 'paid' => '0.00'];
                $monthly['accrued'] = bcadd($monthly['accrued'], $accrual->amount, 2);
                $monthly['paid'] = bcadd($monthly['paid'], $balance->paidAmount, 2);
                $months[$month] = $monthly;

                if ($period->periodStart == $currentPeriodStart && bccomp($accrual->amount, '0', 2) > 0) {
                    $objectAccruals[$id] ??= ['id' => $id, 'name' => $name, 'amount' => '0.00'];
                    $objectAccruals[$id]['amount'] = bcadd($objectAccruals[$id]['amount'], $accrual->amount, 2);
                }

                if ('overdue' === $status) {
                    $overdue = bcadd($overdue, $balance->outstandingAmount, 2);
                    $objectDebts[$id] ??= ['id' => $id, 'name' => $name, 'amount' => '0.00'];
                    $objectDebts[$id]['amount'] = bcadd($objectDebts[$id]['amount'], $balance->outstandingAmount, 2);
                }
            }
        }

        ksort($months);

        return new ObjectTaxReportSummary(
            $accrued,
            $paid,
            $outstanding,
            $overdue,
            bcsub($outstanding, $overdue, 2),
            $includesUnaccrued ? $missing : null,
            array_slice(array_values($months), -12),
            $this->largestObjectAmounts($objectDebts, 5, 'Остальные объекты'),
            $this->largestObjectAmounts($objectAccruals, 7, 'Остальные'),
        );
    }

    /**
     * @param array<int, array{id: int, name: string, amount: string}> $amounts
     *
     * @return list<array{id: ?int, name: string, amount: string}>
     */
    private function largestObjectAmounts(array $amounts, int $limit, string $otherLabel): array
    {
        usort($amounts, static fn (array $left, array $right): int => bccomp($right['amount'], $left['amount'], 2)
            ?: $left['id'] <=> $right['id']);

        $largest = array_slice($amounts, 0, $limit);
        if (count($amounts) > $limit) {
            $otherAmount = '0.00';
            foreach (array_slice($amounts, $limit) as $object) {
                $otherAmount = bcadd($otherAmount, $object['amount'], 2);
            }
            $largest[] = ['id' => null, 'name' => $otherLabel, 'amount' => $otherAmount];
        }

        return $largest;
    }

    private function matchesStatus(?string $filter, string $status, ObjectTaxBalance $balance): bool
    {
        $settled = in_array($status, ['paid', 'paidLate'], true);

        return match ($filter) {
            null => true,
            'paid' => $settled,
            'partial' => !$settled && bccomp($balance->paidAmount, '0', 2) > 0,
            'debt' => 'overdue' === $status,
            'unpaid' => 'awaitingPayment' === $status && '0.00' === $balance->paidAmount,
            default => false,
        };
    }
}
