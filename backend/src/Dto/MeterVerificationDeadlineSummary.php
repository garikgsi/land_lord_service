<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class MeterVerificationDeadlineSummary
{
    /**
     * @param list<array{id: int, name: string, count: int, monthlyCounts: list<int>}> $installedByUtility
     * @param list<array{month: string, count: int}>                                   $months
     */
    public function __construct(
        public int $installed,
        public int $overdue,
        public ?string $nextDate,
        public ?string $nextObjectName,
        public ?string $nextUtilityName,
        public array $installedByUtility,
        public array $months,
    ) {
    }
}
