<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Calendar\CalendarScope;
use App\Entity\AccessToken;
use App\Entity\User;
use App\Notification\NotificationKind;
use App\Service\NotificationService;
use App\Service\RoleCalendarService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class CalendarTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        if (!str_ends_with($this->em->getConnection()->getDatabase(), '_test')) {
            throw new \LogicException('A separate test database is required.');
        }
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    public function testScopesFollowRolesAndLegacyRoutesCannotBypassTheRestriction(): void
    {
        [, $attorney] = $this->session(['ROLE_LAWYER']);
        [, $combined] = $this->session(['ROLE_TECHNICIAN', 'ROLE_ACCOUNTANT']);
        [, $director] = $this->session(['ROLE_DIRECTOR']);
        [, $admin] = $this->session(['ROLE_ADMIN']);
        [, $viewer] = $this->session([]);
        $range = '?start=2027-01-01&end=2027-02-01';

        self::assertSame(['all', 'lawyer', 'personal'], $this->scopes($attorney));
        self::assertSame(['all', 'technician', 'accountant', 'personal'], $this->scopes($combined));
        self::assertSame(['all', 'lawyer', 'technician', 'accountant', 'personal'], $this->scopes($director));
        self::assertSame($this->scopes($director), $this->scopes($admin));
        self::assertSame(['all', 'personal'], $this->scopes($viewer));
        $this->call('GET', '/api/calendar/technician/events'.$range, $attorney, expected: 403);
        $this->call('GET', '/api/calendar/meters'.$range, $attorney, expected: 403);
        $this->call('GET', '/api/calendar/contracts'.$range, $combined, expected: 403);
        $this->call('PUT', '/api/calendar/technician/events/1/complete', $attorney, expected: 403);
    }

    public function testObjectTaxPaymentNotificationLinksToTheSharedAccountantTask(): void
    {
        [$accountant, $accountantToken] = $this->session(['ROLE_ACCOUNTANT']);
        [, $directorToken] = $this->session(['ROLE_DIRECTOR']);
        [, $lawyerToken] = $this->session(['ROLE_LAWYER']);
        $calendar = static::getContainer()->get(RoleCalendarService::class);
        $kind = NotificationKind::ObjectTaxPayment->code();
        $title = 'Оплатить Имущественный налог за 2026 год по объекту Объект1';
        $dueDate = '2027-01-15';
        $eventId = $calendar->publishNew(CalendarScope::Accountant, 'tax-test:'.$accountant->getId(), $kind, 'object-tax-accrual', 123, [
            'start' => $dueDate,
            'title' => $title,
            'category' => 'object-tax-payment',
        ]);
        self::assertNotNull($eventId);
        $notification = static::getContainer()->get(NotificationService::class)->notify(
            $accountant,
            $kind,
            $title,
            $title,
            new \DateTimeImmutable($dueDate),
            deduplicationKey: 'personal:'.$eventId,
        );
        $record = $this->call('GET', '/api/notifications/'.$notification->getId(), $accountantToken);
        self::assertSame($title, $record['message']);
        self::assertSame('/calendar?event='.$eventId.'&date='.$dueDate, $record['taskPath']);
        $range = '?start=2027-01-15&end=2027-01-16';
        $eventIds = array_column($this->call('GET', '/api/calendar/accountant/events'.$range, $accountantToken)['items'], 'roleEventId');
        self::assertContains($eventId, $eventIds);
        $eventIds = array_column($this->call('GET', '/api/calendar/all/events'.$range, $directorToken)['items'], 'roleEventId');
        self::assertContains($eventId, $eventIds);
        $this->call('GET', '/api/calendar/accountant/events'.$range, $lawyerToken, expected: 403);
    }

    public function testTaskSummaryCountsDueTasksAndListsPreviousMonthsByDeadline(): void
    {
        static::getContainer()->set('clock', new MockClock('2027-02-28 21:05:00 UTC'));
        $calendar = static::getContainer()->get(RoleCalendarService::class);
        if (!$calendar->isAvailable()) {
            self::markTestSkipped('Apply Version20261204180000 to the test database manually.');
        }

        [$lawyerUser, $lawyer] = $this->session(['ROLE_LAWYER']);
        [, $director] = $this->session(['ROLE_DIRECTOR']);
        [, $viewer] = $this->session([]);
        $url = '/api/calendar/tasks';
        $before = $this->call('GET', $url, $lawyer);
        $viewerBefore = $this->call('GET', $url, $viewer);

        $personal = '/api/calendar/personal/events';
        $assigned = $this->call('POST', $personal, $director, [
            'title' => 'Поручение', 'date' => '2027-02-28', 'responsibleId' => $lawyerUser->getId(),
        ], 201);
        $old = $this->call('POST', $personal, $lawyer, ['title' => 'Старое событие', 'date' => '2025-01-31'], 201);
        $current = $this->call('POST', $personal, $lawyer, ['title' => 'Текущий месяц', 'date' => '2027-03-01'], 201);
        $this->call('POST', $personal, $lawyer, ['title' => 'Будущий месяц', 'date' => '2027-04-01'], 201);
        $this->call('POST', $personal, $lawyer, ['title' => 'Завтрашнее событие', 'date' => '2027-03-02'], 201);
        $this->call('POST', $personal, $viewer, ['title' => 'Чужое событие', 'date' => '2026-01-30'], 201);

        $key = 'task-summary-'.bin2hex(random_bytes(6));
        $role = $calendar->publishNew(CalendarScope::Lawyer, $key, 'contract.expiry', 'contract', 42, [
            'title' => 'Продление договора', 'start' => '2026-12-10',
        ]);
        $calendar->publishNew(CalendarScope::Lawyer, $key.'-future', 'contract.expiry', 'contract', 42, [
            'title' => 'Будущее продление договора', 'start' => '2027-03-02',
        ]);
        $calendar->publishNew(CalendarScope::Accountant, $key.'-accountant', 'object_tax.payment', 'object_tax_accrual', 42, [
            'title' => 'Событие бухгалтера', 'start' => '2026-12-11',
        ]);
        $this->call('PUT', $personal.'/'.$old['personalEventId'].'/complete', $lawyer);
        $this->call('PUT', $personal.'/'.$current['personalEventId'].'/complete', $lawyer);
        $old = $this->call('POST', $personal, $lawyer, ['title' => 'Старый дедлайн', 'date' => '2025-01-31'], 201);
        $this->call('POST', $personal, $lawyer, ['title' => 'Начало месяца', 'date' => '2027-03-01'], 201);

        $summary = $this->call('GET', $url, $lawyer);
        self::assertSame($before['pendingCount'] + 4, $summary['pendingCount']);
        $newOverdue = array_values(array_filter($summary['overdueTasks'], static fn (array $task): bool => !in_array($task, $before['overdueTasks'], true)));
        self::assertSame([
            ['id' => $old['id'], 'title' => 'Старый дедлайн', 'date' => '2025-01-31'],
            ['id' => 'role-'.$role, 'title' => 'Продление договора', 'date' => '2026-12-10'],
            ['id' => $assigned['id'], 'title' => 'Поручение', 'date' => '2027-02-28'],
        ], $newOverdue);

        $this->call('PUT', $personal.'/'.$assigned['personalEventId'].'/complete', $director);
        $after = $this->call('GET', $url, $lawyer);
        self::assertSame($summary['pendingCount'] - 1, $after['pendingCount']);
        self::assertNotContains($newOverdue[2], $after['overdueTasks']);
        self::assertSame($viewerBefore['pendingCount'] + 1, $this->call('GET', $url, $viewer)['pendingCount']);
    }

    public function testCalendarValidatesPersonalTitlesAndDates(): void
    {
        [, $owner] = $this->session([]);

        $this->call('POST', '/api/calendar/personal/events', $owner, ['title' => ' ', 'date' => '2027-02-29'], 422);
        $this->call('POST', '/api/calendar/personal/events', $owner, ['title' => 'Встреча', 'date' => '2027-01-15T10:00:00'], 422);
        $this->call('POST', '/api/calendar/personal/events', $owner, ['title' => 'Встреча', 'date' => '2027-01-15', 'color' => 'red'], 422);
    }

    public function testRoleCompletionIsSharedAndFirstAuthorAndTimeAreKept(): void
    {
        $storage = static::getContainer()->get(RoleCalendarService::class);
        if (!$storage->isAvailable()) {
            self::markTestSkipped('Apply Version20261204180000 to the test database manually.');
        }

        [$first, $firstLawyer] = $this->session(['ROLE_LAWYER']);
        [, $secondLawyer] = $this->session(['ROLE_LAWYER']);
        [, $director] = $this->session(['ROLE_DIRECTOR']);
        [, $admin] = $this->session(['ROLE_ADMIN']);
        $key = 'calendar-test-'.bin2hex(random_bytes(6));
        $event = [
            'title' => 'Продлить договор ООО Пример', 'start' => '2027-01-15', 'category' => 'contract-renewal',
            'allDay' => true, 'description' => 'Истекает срок аренды.', 'links' => [],
        ];
        self::assertSame(1, $storage->publish(CalendarScope::Lawyer, $key, 'contract.expiry', 'contract', 42, $event));
        self::assertSame(0, $storage->publish(CalendarScope::Lawyer, $key, 'contract.expiry', 'contract', 42, $event));

        $url = '/api/calendar/lawyer/events';
        $range = '?start=2027-01-15&end=2027-01-16';
        $list = $this->call('GET', $url.$range, $firstLawyer);
        $item = current(array_filter($list['items'], static fn (array $event): bool => 'Продлить договор ООО Пример' === $event['title']));
        self::assertSame('pending', $item['status']);
        self::assertNull($item['completion']);

        $action = $url.'/'.$item['roleEventId'].'/complete';
        $done = $this->call('PUT', $action, $firstLawyer);
        self::assertSame('completed', $done['status']);
        self::assertSame($first->getId(), $done['completion']['userId']);
        self::assertSame('contract.expiry', $done['completion']['kind']);
        self::assertSame('contract', $done['completion']['subjectType']);
        self::assertSame(42, $done['completion']['subjectId']);
        self::assertNotEmpty($done['completion']['completedAt']);
        self::assertSame($done, $this->call('PUT', $action, $secondLawyer));
        self::assertSame($done, $this->call('PUT', $action, $director));
        self::assertSame($done, $this->call('PUT', $action, $admin));
        $directorItems = $this->call('GET', $url.$range, $director)['items'];
        self::assertContains($done, $directorItems);
    }

    public function testAutomaticCompletionRequiresOneMatchingEventAndFollowsRollback(): void
    {
        $calendar = static::getContainer()->get(RoleCalendarService::class);
        if (!$calendar->isAvailable()) {
            self::markTestSkipped('Apply Version20261204180000 to the test database manually.');
        }

        [$actor] = $this->session(['ROLE_LAWYER']);
        $db = $this->em->getConnection();
        $subject = random_int(10000000, 1000000000);
        $key = 'calendar-auto-'.$subject;
        $day = new \DateTimeImmutable('2027-01-15');
        $event = ['start' => $day->format('Y-m-d')];
        $calendar->publish(CalendarScope::Lawyer, $key, 'contract.expiry', 'contract', $subject, $event);
        $calendar->publish(CalendarScope::Lawyer, $key.'-same-day-indexation', 'contract.indexation', 'contract', $subject, $event);
        $calendar->publish(CalendarScope::Lawyer, $key.'-other-date', 'contract.expiry', 'contract', $subject, ['start' => '2027-02-15']);
        $log = static fn (): array => $db->fetchAllAssociative(
            'SELECT e.event_key, c.user_id FROM role_calendar_completions c JOIN role_calendar_events e ON e.id = c.event_id WHERE e.subject_type = ? AND e.subject_id = ?',
            ['contract', $subject],
        );

        $calendar->completeForChange(CalendarScope::Lawyer, 'contract.expiry', 'contract', $subject, $actor);
        self::assertSame([], $log(), 'Two open dates without a precise action date are ambiguous.');

        $db->beginTransaction();
        try {
            $calendar->completeForChange(CalendarScope::Lawyer, 'contract.expiry', 'contract', $subject, $actor, $day);
            self::assertSame([['event_key' => $key, 'user_id' => $actor->getId()]], $log());
        } finally {
            $db->rollBack();
        }
        self::assertSame([], $log(), 'The completion rolls back with the business transaction.');

        $calendar->completeForChange(CalendarScope::Lawyer, 'contract.expiry', 'contract', $subject, $actor, $day);
        self::assertSame([['event_key' => $key, 'user_id' => $actor->getId()]], $log());
    }

    public function testPersonalEventsBelongOnlyToTheUserWhoCreatedThem(): void
    {
        if (!static::getContainer()->get(RoleCalendarService::class)->isAvailable()) {
            self::markTestSkipped('Apply Version20261204180000 to the test database manually.');
        }

        [, $owner] = $this->session(['ROLE_LAWYER']);
        [, $director] = $this->session(['ROLE_DIRECTOR']);
        [, $admin] = $this->session(['ROLE_ADMIN']);
        $url = '/api/calendar/personal/events';
        $event = $this->call('POST', $url, $owner, ['title' => '  Встреча  ', 'date' => '2027-01-15'], 201);
        self::assertSame('Встреча', $event['title']);
        self::assertSame('2027-01-15', $event['start']);
        $range = '?start=2027-01-15&end=2027-01-16';
        self::assertSame([$event], $this->call('GET', $url.$range, $owner)['items']);
        self::assertSame([], $this->call('GET', $url.$range, $director)['items']);
        self::assertSame([], $this->call('GET', $url.$range, $admin)['items']);

        $update = $url.'/'.$event['personalEventId'];
        $body = ['title' => 'Встреча перенесена', 'date' => '2027-01-16'];
        $this->call('PUT', $update, $admin, $body, 404);
        $this->call('PUT', $update, $director, $body, 404);
        $updated = $this->call('PUT', $update, $owner, $body);
        self::assertSame('2027-01-16', $updated['start']);
        self::assertSame('Встреча перенесена', $updated['title']);
        self::assertSame([], $this->call('GET', $url.$range, $owner)['items']);
    }

    public function testOnlyDirectorGetsEmployeeOptionsAndCanAssign(): void
    {
        [$employee, $lawyer] = $this->session(['ROLE_LAWYER']);
        [, $director] = $this->session(['ROLE_DIRECTOR']);
        [, $admin] = $this->session(['ROLE_ADMIN']);

        self::assertTrue($this->call('GET', '/api/calendar/scopes', $director)['canAssign']);
        self::assertFalse($this->call('GET', '/api/calendar/scopes', $admin)['canAssign']);
        self::assertSame($employee->getEmail(), array_column($this->call('GET', '/api/calendar/employees', $director)['items'], 'name', 'id')[$employee->getId()]);
        $this->call('GET', '/api/calendar/employees', $admin, expected: 403);
        $this->call('POST', '/api/calendar/personal/events', $lawyer, [
            'title' => 'Встреча', 'date' => '2027-01-15', 'responsibleId' => $employee->getId(),
        ], 403);
    }

    public function testAllCombinesOnlyTheAllowedRolesAndOwnPersonalEvents(): void
    {
        $storage = static::getContainer()->get(RoleCalendarService::class);
        if (!$storage->isAvailable()) {
            self::markTestSkipped('Apply Version20261204180000 to the test database manually.');
        }

        [, $lawyer] = $this->session(['ROLE_LAWYER']);
        [, $technician] = $this->session(['ROLE_TECHNICIAN']);
        [, $director] = $this->session(['ROLE_DIRECTOR']);
        $key = 'calendar-all-'.bin2hex(random_bytes(6));
        $role = ['start' => '2027-01-15', 'description' => '', 'allDay' => true, 'links' => []];
        $storage->publish(CalendarScope::Lawyer, $key.'-lawyer', 'contract.expiry', 'contract', 42, $role + ['title' => 'Договор', 'category' => 'contract-renewal']);
        $storage->publish(CalendarScope::Technician, $key.'-technician', 'meter.verification', 'meter', 43, $role + ['title' => 'Поверка', 'category' => 'meter-verification']);
        $this->call('POST', '/api/calendar/personal/events', $lawyer, ['title' => 'Юрист: встреча', 'date' => '2027-01-15'], 201);
        $this->call('POST', '/api/calendar/personal/events', $technician, ['title' => 'Технарь: встреча', 'date' => '2027-01-15'], 201);
        $path = '/api/calendar/all/events?start=2027-01-15&end=2027-01-16';

        self::assertEquals(['Юрист: встреча' => 'personal', 'Договор' => 'lawyer'], array_column($this->call('GET', $path, $lawyer)['items'], 'scope', 'title'));
        self::assertEquals(['Технарь: встреча' => 'personal', 'Поверка' => 'technician'], array_column($this->call('GET', $path, $technician)['items'], 'scope', 'title'));
        self::assertEquals(['Договор' => 'lawyer', 'Поверка' => 'technician'], array_column($this->call('GET', $path, $director)['items'], 'scope', 'title'));
    }

    public function testAssignedEventAppearsForTheDirectorAndResponsibleEmployee(): void
    {
        $db = $this->em->getConnection();
        if (!$db->fetchOne("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('personal_calendar_events') AND attname = 'created_by_id' AND NOT attisdropped)")) {
            self::markTestSkipped('Apply Version20261205100000 to the test database manually.');
        }

        [$employee, $owner] = $this->session(['ROLE_LAWYER']);
        [$creator, $director] = $this->session(['ROLE_DIRECTOR']);
        [, $otherDirector] = $this->session(['ROLE_DIRECTOR']);
        $creator->setFirstName('Иван');
        $creator->setLastName('Иванов');
        $this->em->flush();
        $input = ['title' => 'Встреча', 'date' => '2027-01-15', 'description' => 'Подготовить документы', 'color' => '#B6DFE3', 'responsibleId' => $employee->getId()];
        $url = '/api/calendar/personal/events';
        $range = '?start=2027-01-15&end=2027-01-16';
        $event = $this->call('POST', $url, $director, $input, 201);
        self::assertSame('#b6dfe3', $event['color']);
        self::assertSame($input['description'], $event['description']);
        self::assertSame($employee->getId(), $event['responsible']['id']);
        self::assertArrayNotHasKey('createdByName', $event);
        self::assertFalse($event['canEdit']);
        $created = $db->fetchAssociative(
            "SELECT jsonb_exists(to_jsonb(e), 'created_at') AS has_created_at, to_jsonb(e)->>'created_at' AS created_at
             FROM personal_calendar_events e WHERE e.id = ?",
            [$event['personalEventId']],
        );
        if ($created['has_created_at']) {
            self::assertNotEmpty($created['created_at']);
            self::assertSame($created['created_at'], $event['createdAt']);
        } else {
            self::assertArrayNotHasKey('createdAt', $event);
        }
        self::assertSame([$event], $this->call('GET', $url.$range, $director)['items']);
        $assignedEvents = $this->call('GET', $url.$range, $owner)['items'];
        self::assertSame('Иванов Иван', $assignedEvents[0]['createdByName']);
        unset($assignedEvents[0]['createdByName']);
        self::assertSame([array_replace($event, ['canEdit' => true])], $assignedEvents);
        self::assertSame([], $this->call('GET', $url.$range, $otherDirector)['items']);

        $item = $url.'/'.$event['personalEventId'];
        $edit = ['title' => 'Перенести встречу', 'date' => '2027-01-15'];
        $this->call('PUT', $item, $director, $edit, 404);
        $result = $this->call('PUT', $item, $owner, $edit);
        self::assertSame($event['color'], $result['color']);
        self::assertSame($event['description'], $result['description']);
        self::assertSame($event['createdAt'] ?? null, $result['createdAt'] ?? null);
        self::assertSame(null, $this->call('PUT', $item, $owner, [...$edit, 'color' => '', 'description' => ''])['color']);
    }

    public function testAssignmentCompletionIsSharedAndOnlyBothParticipantsCanComplete(): void
    {
        $db = $this->em->getConnection();
        if (!$db->fetchOne("SELECT to_regclass('personal_calendar_completions') IS NOT NULL")) {
            self::markTestSkipped('Apply Version20261205130000 to the test database manually.');
        }

        [$employee, $assignee] = $this->session(['ROLE_LAWYER']);
        [$creator, $director] = $this->session(['ROLE_DIRECTOR']);
        [, $unrelatedDirector] = $this->session(['ROLE_DIRECTOR']);
        $url = '/api/calendar/personal/events';
        $input = ['title' => 'Проверить договор', 'date' => '2027-01-15', 'responsibleId' => $employee->getId()];
        $event = $this->call('POST', $url, $director, $input, 201);
        self::assertSame('pending', $event['status']);
        self::assertTrue($event['canComplete']);
        self::assertNull($event['completion']);

        $path = $url.'/'.$event['personalEventId'];
        $this->call('PUT', $path.'/complete', $unrelatedDirector, expected: 404);

        $done = $this->call('PUT', $path.'/complete', $director);
        self::assertSame('completed', $done['status']);
        self::assertFalse($done['canComplete']);
        self::assertSame($creator->getId(), $done['completion']['userId']);
        self::assertSame($event['personalEventId'], $done['completion']['subjectId']);
        self::assertNotEmpty($done['completion']['completedAt']);
        self::assertSame($done, $this->call('PUT', $path.'/complete', $director));

        $seenByAssignee = array_replace($done, ['canEdit' => true]);
        self::assertSame($seenByAssignee, $this->call('PUT', $path.'/complete', $assignee));
        $range = '?start=2027-01-15&end=2027-01-16';
        self::assertContains($done, $this->call('GET', '/api/calendar/all/events'.$range, $director)['items']);
        self::assertSame([$seenByAssignee], $this->call('GET', $url.$range, $assignee)['items']);
        self::assertSame([], $this->call('GET', $url.$range, $unrelatedDirector)['items']);

        $title = 'Проверить договор ещё раз';
        $updated = $this->call('PUT', $path, $assignee, ['title' => $title, 'date' => $input['date']]);
        self::assertSame(array_replace($seenByAssignee, ['title' => $title]), $updated);

        $second = $this->call('POST', $url, $director, $input, 201);
        $doneByAssignee = $this->call('PUT', $url.'/'.$second['personalEventId'].'/complete', $assignee);
        self::assertSame($employee->getId(), $doneByAssignee['completion']['userId']);
    }

    public function testOwnerCanCompleteTheirOwnPersonalEvent(): void
    {
        $db = $this->em->getConnection();
        if (!$db->fetchOne("SELECT to_regclass('personal_calendar_completions') IS NOT NULL")) {
            self::markTestSkipped('Apply Version20261205130000 to the test database manually.');
        }

        [$owner, $token] = $this->session(['ROLE_LAWYER']);
        [, $otherDirector] = $this->session(['ROLE_DIRECTOR']);
        $url = '/api/calendar/personal/events';
        $input = ['title' => 'Встреча', 'date' => '2027-01-16'];
        $event = $this->call('POST', $url, $token, $input, 201);
        self::assertSame('pending', $event['status']);
        self::assertTrue($event['canComplete']);
        self::assertNull($event['responsible']);
        self::assertArrayNotHasKey('createdByName', $event);

        $range = '?start=2027-01-16&end=2027-01-17';
        self::assertSame([$event], $this->call('GET', $url.$range, $token)['items']);

        $path = $url.'/'.$event['personalEventId'];
        $this->call('PUT', $path.'/complete', $otherDirector, expected: 404);
        $completed = $this->call('PUT', $path.'/complete', $token);
        self::assertSame('completed', $completed['status']);
        self::assertFalse($completed['canComplete']);
        self::assertSame('personal.event', $completed['completion']['kind']);
        self::assertSame($event['personalEventId'], $completed['completion']['subjectId']);
        self::assertSame($owner->getId(), $completed['completion']['userId']);
        self::assertNotEmpty($completed['completion']['completedAt']);
        self::assertSame($completed, $this->call('PUT', $path.'/complete', $token));
        self::assertSame([$completed], $this->call('GET', $url.$range, $token)['items']);

        $renamed = $this->call('PUT', $path, $token, [...$input, 'title' => 'Встреча с арендатором']);
        self::assertSame($completed['completion'], $renamed['completion']);
        self::assertSame('completed', $renamed['status']);
    }

    private function scopes(string $token): array
    {
        return array_column($this->call('GET', '/api/calendar/scopes', $token)['items'], 'id');
    }

    private function session(array $roles): array
    {
        $user = new User(bin2hex(random_bytes(8)).'@calendar.test');
        $user->setRoles($roles);
        $user->setActive(true);
        $token = bin2hex(random_bytes(32));
        $this->em->persist($user);
        $this->em->persist(new AccessToken($user, $token, new \DateTimeImmutable('+1 hour')));
        $this->em->flush();

        return [$user, $token];
    }

    private function call(string $method, string $path, string $token, ?array $body = null, int $expected = 200): array
    {
        $this->client->request(
            $method,
            $path,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token],
            content: null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame($expected);

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
