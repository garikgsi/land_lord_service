<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\ObjectTaxAccrual;

final readonly class ObjectTaxPeriod
{
    public function __construct(
        public \DateTimeImmutable $periodStart,
        public \DateTimeImmutable $coverageStart,
        public \DateTimeImmutable $periodEnd,
        public \DateTimeImmutable $expectedOn,
        public ?\DateTimeImmutable $paymentDueDate,
        public ?ObjectTaxAccrual $accrual = null,
    ) {
    }
}
