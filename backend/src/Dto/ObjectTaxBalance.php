<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class ObjectTaxBalance
{
    public function __construct(
        public string $paidAmount,
        public string $outstandingAmount,
        public ?string $outstandingAtDeadline,
    ) {
    }
}
