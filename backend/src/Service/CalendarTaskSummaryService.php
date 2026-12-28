<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\CalendarTaskSummary;
use App\Entity\User;
use Psr\Clock\ClockInterface;

final readonly class CalendarTaskSummaryService
{
    public function __construct(
        private RoleCalendarService $roleEvents,
        private PersonalCalendarService $personalEvents,
        private ClockInterface $clock,
    ) {
    }

    public function summarize(User $user): CalendarTaskSummary
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'));
        $today = $now->format('Y-m-d');
        $monthStart = $now->format('Y-m-01');
        $role = $this->roleEvents->summarizePending($user, $monthStart, $today);
        $personal = $this->personalEvents->summarizePending($user, $monthStart, $today);

        $overdue = [...$role->overdueTasks, ...$personal->overdueTasks];
        usort($overdue, static fn (array $a, array $b): int => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return new CalendarTaskSummary($role->pendingCount + $personal->pendingCount, $overdue);
    }
}
