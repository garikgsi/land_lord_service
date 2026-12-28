<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'periods')]
#[ORM\UniqueConstraint(name: 'periods_name_key', columns: ['name'])]
class Period
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public readonly int $id,
        #[ORM\Column(length: 30)]
        public readonly string $name,
    ) {
    }

    public static function idFor(ContractPaymentPeriod $period): int
    {
        return match ($period) {
            ContractPaymentPeriod::Month => 1,
            ContractPaymentPeriod::Quarter => 2,
            ContractPaymentPeriod::Year => 3,
        };
    }

    public function calendarPeriod(): ContractPaymentPeriod
    {
        return match ($this->id) {
            1 => ContractPaymentPeriod::Month,
            2 => ContractPaymentPeriod::Quarter,
            3 => ContractPaymentPeriod::Year,
            default => throw new \LogicException('Unknown billing period.'),
        };
    }
}
