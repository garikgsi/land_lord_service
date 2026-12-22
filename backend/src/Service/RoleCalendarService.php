<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Dto\ContractCalendarQuery;
use App\Entity\User;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final readonly class RoleCalendarService
{
    public function __construct(private Connection $db, private ServiceSettingsService $settings)
    {
    }

    public function isAvailable(): bool
    {
        return (bool) $this->db->fetchOne("SELECT to_regclass('role_calendar_events') IS NOT NULL");
    }

    public function publish(CalendarScope $scope, string $key, string $kind, string $subjectType, int $subjectId, array $event): int
    {
        return null === $this->publishNew($scope, $key, $kind, $subjectType, $subjectId, $event) ? 0 : 1;
    }

    public function publishNew(CalendarScope $scope, string $key, string $kind, string $subjectType, int $subjectId, array $event): ?int
    {
        $id = $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO role_calendar_events (calendar, event_key, kind, subject_type, subject_id, due_date, payload, created_at)
                VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), clock_timestamp())
                ON CONFLICT (event_key) DO NOTHING RETURNING id
                SQL,
            [$scope->value, $key, $kind, $subjectType, $subjectId, $event['start'], json_encode($event, JSON_THROW_ON_ERROR)],
        );

        return false === $id ? null : (int) $id;
    }

    /** @return array{id: int, createdOn: string}|null */
    public function pendingPublication(string $key): ?array
    {
        $row = $this->db->fetchAssociative(
            "SELECT id, (created_at AT TIME ZONE 'UTC')::date AS created_on FROM role_calendar_events e
             WHERE event_key = ? AND NOT EXISTS (SELECT 1 FROM role_calendar_completions c WHERE c.event_id = e.id)",
            [$key],
        );

        return false === $row ? null : ['id' => (int) $row['id'], 'createdOn' => $row['created_on']];
    }

    public function list(CalendarScope $scope, User $user, ContractCalendarQuery $range): array
    {
        $scope->requireAccess($user);
        $calendars = CalendarScope::All === $scope ? CalendarScope::availableRoles($user) : [$scope->value];
        if ([] === $calendars) {
            return [];
        }

        $this->requireStorage();
        $query = $this->select().' WHERE e.calendar IN (?) AND e.due_date >= ? AND e.due_date < ?';
        if (!$this->settings->meterReadingsEnabled()) {
            $query .= " AND e.kind <> 'meter.reading'";
        }

        return array_map($this->present(...), $this->db->fetchAllAssociative(
            $query.' ORDER BY e.due_date, e.id',
            [$calendars, $range->start, $range->end],
            [ArrayParameterType::STRING],
        ));
    }

    public function complete(CalendarScope $scope, int $id, User $actor): array
    {
        $scope->requireAccess($actor);
        $this->requireStorage();

        $params = [$id, $scope->value];
        $where = ' WHERE e.id = ? AND e.calendar = ?';
        if (!$this->settings->meterReadingsEnabled()) {
            $where .= " AND e.kind <> 'meter.reading'";
        }

        $this->db->executeStatement(
            'INSERT INTO role_calendar_completions (event_id, user_id, completed_at)'
            .' SELECT e.id, ?, clock_timestamp() FROM role_calendar_events e'
            .$where.' ON CONFLICT (event_id) DO NOTHING',
            [$actor->getId(), ...$params],
        );

        $row = $this->db->fetchAssociative($this->select().$where, $params);
        if (false === $row) {
            throw new NotFoundHttpException('Событие не найдено.');
        }

        return $this->present($row);
    }

    /** Records a completion in the caller's business transaction. */
    public function completeForChange(
        CalendarScope $scope,
        string $kind,
        string $subjectType,
        int $subjectId,
        ?User $actor,
        ?\DateTimeImmutable $dueDate = null,
        ?\Closure $isComplete = null,
    ): void {
        if (null === $actor?->getId() || !$scope->allows($actor) || !$this->isAvailable()
            || ('meter.reading' === $kind && !$this->settings->meterReadingsEnabled())) {
            return;
        }

        $query = <<<'SQL'
            SELECT e.id FROM role_calendar_events e
            WHERE e.calendar = ? AND e.kind = ? AND e.subject_type = ? AND e.subject_id = ?
              AND NOT EXISTS (SELECT 1 FROM role_calendar_completions c WHERE c.event_id = e.id)
            SQL;
        $params = [$scope->value, $kind, $subjectType, $subjectId];
        if (null !== $dueDate) {
            $query .= ' AND e.due_date = ?';
            $params[] = $dueDate->format('Y-m-d');
        }

        // The event lock serializes concurrent writes towards the same grouped task.
        $ids = $this->db->fetchFirstColumn($query.' ORDER BY e.id LIMIT 2 FOR NO KEY UPDATE', $params);
        if (1 !== count($ids) || (null !== $isComplete && !$isComplete())) {
            return;
        }

        $this->db->executeStatement(
            'INSERT INTO role_calendar_completions (event_id, user_id, completed_at)
             VALUES (?, ?, clock_timestamp()) ON CONFLICT (event_id) DO NOTHING',
            [$ids[0], $actor->getId()],
        );
    }

    private function select(): string
    {
        return <<<'SQL'
            SELECT e.id, e.calendar, e.kind, e.subject_type, e.subject_id, e.payload, c.user_id,
                   to_char(c.completed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS completed_at,
                   NULLIF(concat_ws(' ', u.firstname, u.lastname), '') AS completed_by_name
            FROM role_calendar_events e
            LEFT JOIN role_calendar_completions c ON c.event_id = e.id
            LEFT JOIN users u ON u.id = c.user_id
            SQL;
    }

    private function present(array $row): array
    {
        $snapshot = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);

        return [
            ...$snapshot,
            'id' => 'role-'.$row['id'],
            'roleEventId' => (int) $row['id'],
            'scope' => $row['calendar'],
            'status' => null === $row['completed_at'] ? 'pending' : 'completed',
            'completion' => null === $row['completed_at'] ? null : [
                'kind' => $row['kind'],
                'subjectType' => $row['subject_type'],
                'subjectId' => (int) $row['subject_id'],
                'userId' => (int) $row['user_id'],
                'userName' => $row['completed_by_name'],
                'completedAt' => $row['completed_at'],
            ],
        ];
    }

    private function requireStorage(): void
    {
        if (!$this->isAvailable()) {
            throw new ServiceUnavailableHttpException(message: 'Ролевой календарь станет доступен после обновления базы данных.');
        }
    }
}
