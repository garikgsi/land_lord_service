<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\CalendarTaskSummary;
use App\Dto\ContractCalendarQuery;
use App\Dto\PersonalCalendarEventInput;
use App\Dto\PersonalCalendarEventView;
use App\Entity\CalendarEvent;
use App\Entity\User;
use App\Exception\InputException;
use App\Repository\UserRepository;
use App\Security\Role;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final readonly class PersonalCalendarService
{
    public function __construct(private Connection $db, private UserRepository $users, private EntityManagerInterface $em)
    {
    }

    public function canAssign(User $user): bool
    {
        return $user->isSuperAdmin() || in_array(Role::Director->value, $user->getRoles(), true);
    }

    /** @return list<array{id: int, name: string}> */
    public function employees(User $actor): array
    {
        $this->requireAssignmentPermission($actor);

        $employees = $this->users->findBy(['active' => true, 'blocked' => false], ['lastName' => 'ASC', 'firstName' => 'ASC', 'email' => 'ASC']);
        $items = [];
        foreach ($employees as $employee) {
            if ($employee->getId() !== $actor->getId()) {
                $items[] = ['id' => $employee->getId(), 'name' => $this->name($employee)];
            }
        }

        return $items;
    }

    /** @return list<PersonalCalendarEventView> */
    public function list(User $user, ContractCalendarQuery $range): array
    {
        $this->requireStorage();
        if (!$this->hasDetails()) {
            return array_map($this->legacyView(...), $this->db->fetchAllAssociative(
                'SELECT id, title, event_date FROM personal_calendar_events
                 WHERE user_id = ? AND event_date >= ? AND event_date < ? ORDER BY event_date, id',
                [$user->getId(), $range->start, $range->end],
            ));
        }

        /** @var list<CalendarEvent> $events */
        $events = $this->em->getRepository(CalendarEvent::class)->createQueryBuilder('e')
            ->addSelect('owner', 'creator')
            ->join('e.user', 'owner')
            ->leftJoin('e.createdBy', 'creator')
            ->where('(e.user = :user OR e.createdBy = :user) AND e.eventDate >= :start AND e.eventDate < :end')
            ->setParameter('user', $user)
            ->setParameter('start', new \DateTimeImmutable($range->start), Types::DATE_IMMUTABLE)
            ->setParameter('end', new \DateTimeImmutable($range->end), Types::DATE_IMMUTABLE)
            ->orderBy('e.eventDate', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()->getResult();
        $withCompletion = $this->hasCompletionStorage();
        $eventIds = array_map(static fn (CalendarEvent $event): int => $event->getId(), $events);
        $completions = $withCompletion ? $this->completions($eventIds) : [];
        $creationTimes = $this->creationTimes($eventIds);

        return array_map(fn (CalendarEvent $event): PersonalCalendarEventView => $this->view(
            $event,
            $user,
            $withCompletion,
            $completions[$event->getId()] ?? null,
            $creationTimes,
        ), $events);
    }

    public function summarizePending(User $user, string $monthStart, string $today): CalendarTaskSummary
    {
        $this->requireStorage();
        $query = <<<'SQL'
            SELECT COUNT(*) AS pending_count,
                   COALESCE(json_agg(json_build_object('id', 'personal-' || e.id, 'title', e.title, 'date', e.event_date))
                       FILTER (WHERE e.event_date < :month_start), '[]'::json) AS overdue_tasks
            FROM personal_calendar_events e
            WHERE e.event_date <= :today
            SQL;

        $query .= $this->hasDetails()
            ? ' AND (e.user_id = :user OR e.created_by_id = :user)'
            : ' AND e.user_id = :user';

        if ($this->hasCompletionStorage()) {
            $query .= ' AND NOT EXISTS (SELECT 1 FROM personal_calendar_completions c WHERE c.event_id = e.id)';
        }

        return CalendarTaskSummary::fromRow($this->db->fetchAssociative($query, [
            'month_start' => $monthStart,
            'today' => $today,
            'user' => $user->getId(),
        ]));
    }

    public function create(User $user, PersonalCalendarEventInput $input): PersonalCalendarEventView
    {
        $responsible = $user;
        if (null !== $input->responsibleId) {
            $this->requireAssignmentPermission($user);
            $responsible = $this->users->findOneBy(['id' => $input->responsibleId, 'active' => true, 'blocked' => false])
                ?? throw new InputException('responsibleId', 'Выберите активного сотрудника.');
        }

        $this->requireStorage();
        if ($this->hasDetails()) {
            $event = new CalendarEvent(
                $responsible,
                trim($input->title),
                new \DateTimeImmutable($input->date),
                trim($input->description ?? ''),
                $this->normalizeColor($input->color),
                $user,
            );
            $this->em->persist($event);
            $this->em->flush();

            return $this->view($event, $user, $this->hasCompletionStorage());
        }

        $this->requireCompatibleInput($input);

        return $this->legacyView($this->db->fetchAssociative(
            'INSERT INTO personal_calendar_events (user_id, title, event_date) VALUES (?, ?, ?) RETURNING id, title, event_date',
            [$responsible->getId(), trim($input->title), $input->date],
        ));
    }

    public function update(User $user, int $id, PersonalCalendarEventInput $input): PersonalCalendarEventView
    {
        if (null !== $input->responsibleId) {
            throw new InputException('responsibleId', 'Ответственного выбирают при создании события.');
        }
        $this->requireStorage();
        if (!$this->hasDetails()) {
            $this->requireCompatibleInput($input);
            $row = $this->db->fetchAssociative(
                'UPDATE personal_calendar_events SET title = ?, event_date = ? WHERE id = ? AND user_id = ? RETURNING id, title, event_date',
                [trim($input->title), $input->date, $id, $user->getId()],
            );
            if (false === $row) {
                throw new NotFoundHttpException('Событие не найдено.');
            }

            return $this->legacyView($row);
        }

        return $this->db->transactional(function () use ($user, $id, $input): PersonalCalendarEventView {
            $event = $this->em->getRepository(CalendarEvent::class)->createQueryBuilder('e')
                ->where('e.id = :id AND e.user = :user')
                ->setParameter('id', $id)
                ->setParameter('user', $user)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();
            if (null === $event) {
                throw new NotFoundHttpException('Событие не найдено.');
            }
            $event->setTitle(trim($input->title));
            $event->setEventDate(new \DateTimeImmutable($input->date));
            if (null !== $input->description) {
                $event->setDescription(trim($input->description));
            }
            if (null !== $input->color) {
                $event->setColor($this->normalizeColor($input->color));
            }
            $this->em->flush();
            $withCompletion = $this->hasCompletionStorage();

            return $this->view($event, $user, $withCompletion, $withCompletion ? $this->completions([$id])[$id] ?? null : null);
        });
    }

    public function complete(User $actor, int $id): PersonalCalendarEventView
    {
        if (!$this->hasCompletionStorage()) {
            throw new ServiceUnavailableHttpException(message: 'Для отметки о выполнении событий нужно обновить базу данных.');
        }

        $where = ' WHERE e.id = ? AND (e.user_id = ? OR e.created_by_id = ?)';
        $params = [$id, $actor->getId(), $actor->getId()];
        $this->db->executeStatement(
            'INSERT INTO personal_calendar_completions (event_id, user_id, completed_at)
             SELECT e.id, ?, clock_timestamp() FROM personal_calendar_events e'
            .$where.' ON CONFLICT (event_id) DO NOTHING',
            [$actor->getId(), ...$params],
        );

        $completion = $this->completions([$id])[$id] ?? null;
        $event = $this->em->find(CalendarEvent::class, $id);
        if (null === $event || null === $completion
            || !in_array($actor->getId(), [$event->getUser()->getId(), $event->getCreatedBy()?->getId()], true)) {
            throw new NotFoundHttpException('Событие не найдено.');
        }

        return $this->view($event, $actor, true, $completion);
    }

    /**
     * @param list<int> $eventIds
     *
     * @return array<int, array{userId: int, userName: string, completedAt: string}>
     */
    private function completions(array $eventIds): array
    {
        if ([] === $eventIds) {
            return [];
        }

        $rows = $this->db->fetchAllAssociativeIndexed(
            <<<'SQL'
                SELECT c.event_id, c.user_id,
                       to_char(c.completed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS completed_at,
                       COALESCE(NULLIF(btrim(concat_ws(' ', u.firstname, u.lastname)), ''), u.email) AS user_name
                FROM personal_calendar_completions c JOIN users u ON u.id = c.user_id
                WHERE c.event_id IN (?)
                SQL,
            [$eventIds],
            [ArrayParameterType::INTEGER],
        );

        return array_map(static fn (array $row): array => [
            'userId' => (int) $row['user_id'],
            'userName' => $row['user_name'],
            'completedAt' => $row['completed_at'],
        ], $rows);
    }

    /** @param list<int> $eventIds
     *
     * @return array<int, string|null>
     */
    private function creationTimes(array $eventIds): array
    {
        if ([] === $eventIds) {
            return [];
        }

        return $this->db->fetchAllKeyValue(
            "SELECT e.id, to_jsonb(e)->>'created_at' FROM personal_calendar_events e WHERE e.id IN (?)",
            [$eventIds],
            [ArrayParameterType::INTEGER],
        );
    }

    private function normalizeColor(?string $color): ?string
    {
        return null === $color || '' === $color ? null : strtolower($color);
    }

    private function name(User $user): string
    {
        return trim($user->getFirstName().' '.$user->getLastName()) ?: $user->getEmail();
    }

    /**
     * @param array{userId: int, userName: string, completedAt: string}|null $completion
     * @param array<int, string|null>|null                                   $creationTimes
     */
    private function view(
        CalendarEvent $event,
        User $actor,
        bool $withCompletion,
        ?array $completion = null,
        ?array $creationTimes = null
    ): PersonalCalendarEventView
    {
        $owner = $event->getUser();
        $isOwner = $owner->getId() === $actor->getId();
        $creator = $event->getCreatedBy();
        $assigned = null !== $creator && $creator->getId() !== $owner->getId();
        $creatorName = $assigned && $isOwner ? trim($creator->getLastName().' '.$creator->getFirstName()) : '';
        $creationTimes ??= $this->creationTimes([$event->getId()]);

        return new PersonalCalendarEventView(
            $event->getId(),
            $event->getTitle(),
            $event->getDescription(),
            $event->getColor(),
            $event->getEventDate()->format('Y-m-d'),
            $isOwner,
            $assigned ? ['id' => $owner->getId(), 'name' => $this->name($owner)] : null,
            $withCompletion,
            $completion,
            createdByName: '' === $creatorName ? null : $creatorName,
            createdAt: $creationTimes[$event->getId()] ?? null,
        );
    }

    /** @param array{id: int|string, title: string, event_date: string} $row */
    private function legacyView(array $row): PersonalCalendarEventView
    {
        return new PersonalCalendarEventView((int) $row['id'], $row['title'], '', null, $row['event_date'], true);
    }

    private function requireAssignmentPermission(User $user): void
    {
        if (!$this->canAssign($user)) {
            throw new AccessDeniedHttpException('Назначать события сотрудникам может директор.');
        }
    }

    private function requireStorage(): void
    {
        if (!(bool) $this->db->fetchOne("SELECT to_regclass('personal_calendar_events') IS NOT NULL")) {
            throw new ServiceUnavailableHttpException(message: 'Личный календарь станет доступен после обновления базы данных.');
        }
    }

    private function hasCompletionStorage(): bool
    {
        return (bool) $this->db->fetchOne("SELECT to_regclass('personal_calendar_completions') IS NOT NULL");
    }

    private function hasDetails(): bool
    {
        return (bool) $this->db->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('personal_calendar_events')
             AND attname = 'created_by_id' AND NOT attisdropped)",
        );
    }

    private function requireCompatibleInput(PersonalCalendarEventInput $input): void
    {
        if ('' !== trim($input->description ?? '') || null !== $this->normalizeColor($input->color) || null !== $input->responsibleId) {
            throw new ServiceUnavailableHttpException(message: 'Для описания, цвета и назначения события нужно обновить базу данных.');
        }
    }
}
