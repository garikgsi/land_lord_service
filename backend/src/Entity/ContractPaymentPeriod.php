<?php

declare(strict_types=1);

namespace App\Entity;

enum ContractPaymentPeriod: string
{
    case Month = 'month';
    case Quarter = 'quarter';
    case Year = 'year';

    public function months(): int
    {
        return match ($this) {
            self::Month => 1,
            self::Quarter => 3,
            self::Year => 12,
        };
    }

    public function start(\DateTimeImmutable $date): \DateTimeImmutable
    {
        $month = intdiv((int) $date->format('n') - 1, $this->months()) * $this->months() + 1;

        return $date->setDate((int) $date->format('Y'), $month, 1)->setTime(0, 0);
    }

    public function next(\DateTimeImmutable $start): \DateTimeImmutable
    {
        return $start->modify(sprintf('+%d months', $this->months()));
    }
}
