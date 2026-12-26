<?php

declare(strict_types=1);

namespace App\Entity;

final readonly class ContractPaymentTerms
{
    public function __construct(
        public ContractPaymentOrder $order = ContractPaymentOrder::Advance,
        public ContractPaymentPeriod $period = ContractPaymentPeriod::Month,
        public ?int $day = 5,
    ) {
    }

    public function dueDate(
        \DateTimeImmutable $periodStart,
        \DateTimeImmutable $leaseStart,
        \DateTimeImmutable $leaseEnd,
        ?\DateTimeImmutable $signedAt = null,
    ): \DateTimeImmutable {
        $next = $this->period->next($periodStart);
        $due = $this->calendarDueDate($periodStart);

        if (ContractPaymentOrder::Credit === $this->order && $this->period->start($leaseEnd) == $periodStart && $leaseEnd < $next->modify('-1 day')) {
            return $leaseEnd->modify('+5 days');
        }
        $firstAvailableDay = max($leaseStart, $signedAt ?? $leaseStart);
        if (ContractPaymentOrder::Advance === $this->order && $this->period->start($leaseStart) == $periodStart && $firstAvailableDay > $due) {
            return $firstAvailableDay->modify('+5 days');
        }

        return $due;
    }

    public function calendarDueDate(\DateTimeImmutable $periodStart): \DateTimeImmutable
    {
        $dueMonth = ContractPaymentOrder::Advance === $this->order ? $periodStart : $this->period->next($periodStart);
        $lastDay = (int) $dueMonth->format('t');
        $dueDay = min($this->day ?? $lastDay, $lastDay);

        return $dueMonth->modify(sprintf('+%d days', $dueDay - 1));
    }
}
