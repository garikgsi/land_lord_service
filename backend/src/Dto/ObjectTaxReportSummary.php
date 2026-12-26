<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class ObjectTaxReportSummary
{
    /**
     * @param list<array{month: string, accrued: string, paid: string}> $months
     * @param list<array{id: ?int, name: string, amount: string}>       $objectDebts
     * @param list<array{id: ?int, name: string, amount: string}>       $objectAccruals
     */
    public function __construct(
        public string $accrued,
        public string $paid,
        public string $outstanding,
        public string $overdue,
        public string $notOverdue,
        public ?int $missing,
        public array $months,
        public array $objectDebts,
        public array $objectAccruals,
    ) {
    }
}
