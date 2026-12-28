<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class CalendarTaskSummary
{
    /** @param list<array{id: string, title: string, date: string}> $overdueTasks */
    public function __construct(public int $pendingCount, public array $overdueTasks)
    {
    }

    /** @param array{pending_count: int|string, overdue_tasks: string} $row */
    public static function fromRow(array $row): self
    {
        $tasks = json_decode($row['overdue_tasks'], true, flags: JSON_THROW_ON_ERROR);

        return new self((int) $row['pending_count'], $tasks);
    }
}
