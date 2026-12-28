<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\NotificationDeliveryWindow;
use App\Dto\NotificationTypeInput;
use App\Entity\AccessToken;
use App\Entity\Contract;
use App\Entity\ContractType;
use App\Entity\LandLord;
use App\Entity\Ownership;
use App\Entity\RentalObject;
use App\Entity\Renter;
use App\Entity\Space;
use App\Entity\User;
use App\Notification\ContractNotificationEvent;
use App\Notification\NotificationChannel;
use App\Notification\NotificationKind;
use App\Notification\NotificationSenderInterface;
use App\Notification\PushNotificationSender;
use App\Service\ContractNotificationService;
use App\Service\ContractService;
use App\Service\NotificationChannelScheduleService;
use App\Service\NotificationDeliveryService;
use App\Service\NotificationService;
use App\Service\NotificationTypeService;
use App\Service\ProductionCalendarService;
use App\Service\RoleCalendarService;
use App\Service\ServiceSettingsService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class NotificationTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private NotificationService $notifications;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        if (!str_ends_with($this->em->getConnection()->getDatabase(), '_test')) {
            throw new \LogicException('A separate test database is required.');
        }
        $this->em->getConnection()->beginTransaction();
        $this->notifications = static::getContainer()->get(NotificationService::class);
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    private function user(array $roles = []): User
    {
        $user = new User(bin2hex(random_bytes(8)).'@notification.test');
        $user->setRoles($roles);
        $user->setActive(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function call(string $method, string $path, ?User $user, ?array $body = null): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $user) {
            $token = bin2hex(random_bytes(32));
            $this->em->persist(new AccessToken($this->em->find(User::class, $user->getId()), $token, new \DateTimeImmutable('+1 hour')));
            $this->em->flush();
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request($method, $path, server: $headers, content: null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));

        $response = $this->client->getResponse();
        if (204 === $response->getStatusCode()) {
            return [];
        }

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function contract(string $end = '2027-03-31', int $typeId = 1, bool $signed = true): Contract
    {
        $owner = new LandLord('Owner');
        $object = new RentalObject($owner, '100', 'Object', 'Address');
        $space = new Space($object, 'Space', '50');
        $renter = new Renter($this->em->find(Ownership::class, 1), 'Renter');
        $contract = new Contract($space, $renter, $owner, $this->em->find(ContractType::class, $typeId), '0', new \DateTimeImmutable($end), new \DateTimeImmutable('2026-01-01'), 'N-1', '100');
        $contract->setSigned($signed);
        foreach ([$owner, $object, $space, $renter, $contract] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return $contract;
    }

    private function generator(): ContractNotificationService
    {
        return new ContractNotificationService($this->em, static::getContainer()->get(ContractService::class), $this->notifications, static::getContainer()->get(\App\Service\NotificationTypeService::class), ['db']);
    }

    public function testOnlyAdministratorsCanChangeGlobalServiceSettings(): void
    {
        $technician = $this->user(['ROLE_TECHNICIAN']);
        $this->call('GET', '/api/settings', null);
        self::assertResponseStatusCodeSame(401);
        $settings = $this->call('GET', '/api/settings', $technician);
        self::assertResponseIsSuccessful();
        self::assertIsBool($settings['meterReadingsEnabled']);
        $this->call('PUT', '/api/settings', $technician, ['meterReadingsEnabled' => false]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testGlobalSettingsHideReadingRemindersAndKeepVerificationReminders(): void
    {
        if (!$this->em->getConnection()->fetchOne("SELECT to_regclass('service_settings') IS NOT NULL")) {
            self::markTestSkipped('Apply Version20261202140000 to the test database first.');
        }

        $admin = $this->user(['ROLE_ADMIN']);
        $superAdmin = $this->user(['ROLE_SUPER_ADMIN']);
        $technician = $this->user(['ROLE_TECHNICIAN']);
        $date = new \DateTimeImmutable('2027-01-25');
        $this->notifications->notify($technician, 'meter.reading', 'Передать показания', 'Срок передачи', $date);
        $this->notifications->notify($technician, 'meter.verification', 'Поверка', 'Срок поверки', $date);

        self::assertSame(['meterReadingsEnabled' => false], $this->call('PUT', '/api/settings', $admin, ['meterReadingsEnabled' => false]));
        self::assertSame(['meterReadingsEnabled' => false], $this->call('GET', '/api/settings', $technician));
        self::assertSame(['meter.verification'], array_column($this->call('GET', '/api/notifications', $technician)['items'], 'kind'));
        self::assertSame(1, $this->notifications->unreadCount($technician));
        self::assertCount(1, $this->notifications->calendar($technician, new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-02-01')));
        self::assertSame(0, static::getContainer()->get(\App\Service\MeterNotificationService::class)->generate($date));

        self::assertSame(['meterReadingsEnabled' => true], $this->call('PUT', '/api/settings', $superAdmin, ['meterReadingsEnabled' => true]));
        self::assertSame(['meterReadingsEnabled' => true], $this->call('GET', '/api/settings', $technician));
        $roleCalendarActive = (bool) $this->em->getConnection()->fetchOne("SELECT to_regclass('role_calendar_events') IS NOT NULL");
        self::assertSame($roleCalendarActive ? 1 : 2, $this->notifications->unreadCount($technician));
    }

    public function testPersonalScopeIncludesNoAdministrativeBypass(): void
    {
        $first = $this->user();
        $second = $this->user(['ROLE_ADMIN']);
        $own = $this->notifications->notify($first, 'test', 'Own title', 'Own message', new \DateTimeImmutable('2027-03-31'));
        $this->notifications->notify($second, 'test', 'Other title', 'Other message');
        $list = $this->call('GET', '/api/notifications', $first);
        $count = $this->call('GET', '/api/notifications/unread-count', $first);
        $this->call('GET', '/api/notifications/'.$own->getId(), $second);
        $foreignRead = $this->client->getResponse()->getStatusCode();
        $this->call('PUT', '/api/notifications/'.$own->getId().'/read', $second);
        $foreignWrite = $this->client->getResponse()->getStatusCode();
        $calendar = $this->call('GET', '/api/notifications/calendar?start=2027-03-01&end=2027-04-01', $second);

        self::assertSame([[$own->getId()], 1, 404, 404, []], [array_column($list['items'], 'id'), $count['unreadCount'], $foreignRead, $foreignWrite, $calendar['items']]);
    }

    public function testReadIsIdempotentBulkReadIsPersonalAndReadDatesStayInCalendar(): void
    {
        $user = $this->user();
        $other = $this->user();
        $one = $this->notifications->notify($user, 'test', 'First', 'Message', new \DateTimeImmutable('2027-03-01'));
        $two = $this->notifications->notify($user, 'test', 'Second', 'Message', new \DateTimeImmutable('2027-03-31'));
        $this->notifications->notify($user, 'test', 'No date', 'Message');
        $this->notifications->notify($other, 'test', 'Other user', 'Message');
        $read = $this->call('PUT', '/api/notifications/'.$one->getId().'/read', $user);
        $again = $this->call('PUT', '/api/notifications/'.$one->getId().'/read', $user);
        $all = $this->call('PUT', '/api/notifications/read-all', $user);
        $otherCount = $this->call('GET', '/api/notifications/unread-count', $other);
        $calendar = $this->call('GET', '/api/notifications/calendar?start=2027-03-01&end=2027-04-01', $user);
        $list = $this->call('GET', '/api/notifications?status=unread', $user);

        self::assertSame(
            [true, true, 0, 1, ['notification-'.$one->getId(), 'notification-'.$two->getId()], [], '#2fb344'],
            [null !== $read['readAt'], $read['readAt'] === $again['readAt'], $all['unreadCount'], $otherCount['unreadCount'],
                array_column($calendar['items'], 'id'), $list['items'], $calendar['items'][0]['color']]
        );
    }

    public function testCalendarCompletionIsExplicitAndKeepsTheEventCategory(): void
    {
        $user = $this->user();
        $record = $this->notifications->notify(
            $user,
            'test',
            'Проверка уведомления',
            'Тестовое уведомление.',
            new \DateTimeImmutable('2027-03-01'),
            '/unity-provider-contracts/999999',
        );
        $id = $record->getId();
        $path = '/api/notifications/calendar?start=2027-03-01&end=2027-04-01';
        $opened = $this->call('GET', '/api/notifications/'.$id, $user);
        $before = $this->call('GET', $path, $user)['items'][0];
        $this->call('PUT', '/api/notifications/'.$id.'/read', $user);
        $after = $this->call('GET', $path, $user)['items'][0];

        self::assertNull($opened['readAt']);
        self::assertSame('pending', $before['status']);
        self::assertSame('completed', $after['status']);
        self::assertSame('other', $before['category']);
        self::assertSame($before['category'], $after['category']);
        self::assertSame($id, $after['notificationId']);
        self::assertSame('Тестовое уведомление.', $after['description']);
        self::assertSame(['/unity-provider-contracts/999999'], array_column($after['links'], 'path'));
    }

    public function testCalendarNamesAllCommunicationsFromTheSavedReadingReminder(): void
    {
        $owner = new LandLord('Owner');
        $object = new RentalObject($owner, '100', 'Корпус А', 'Адрес');
        $this->em->persist($owner);
        $this->em->persist($object);
        $this->em->flush();

        $message = "Объект: Корпус А.\nСрок передачи показаний: 31.03.2027.\nСчётчики без показаний за 03.2027:\nВода — 2\nЭлектричество — 1";
        $event = $this->notifications->calendarReminder(
            'meter.reading',
            'Передача показаний: Корпус А',
            $message,
            new \DateTimeImmutable('2027-03-31'),
            '/objects/'.$object->getId(),
        );

        self::assertSame([
            'text' => 'Передать показания', 'communication' => 'Вода, Электричество', 'objectName' => 'Корпус А',
        ], $event['calendarLabel'] ?? null);
        self::assertSame('Передача показаний: Корпус А', $event['summary']);
        self::assertSame($message, $event['description']);
    }

    public function testDeduplicationIsPerRecipientAndChannelsHaveIndependentOutboxRows(): void
    {
        $user = $this->user();
        $first = $this->notifications->notify($user, 'test', 'First title', 'First body', channels: [NotificationChannel::Db, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::Db], deduplicationKey: 'event-1');
        $again = $this->notifications->notify($user, 'test', 'Changed title', 'Changed body', deduplicationKey: 'event-1');
        $other = $this->notifications->notify($this->user(), 'test', 'Other', 'Other', deduplicationKey: 'event-1');
        $channels = $this->em->getConnection()->fetchAllKeyValue('SELECT channel, status FROM notification_deliveries WHERE notification_id = ? ORDER BY channel', [$first->getId()]);

        self::assertSame(
            [true, true, 'First title', ['db' => 'sent', 'email' => 'pending', 'push' => 'pending']],
            [$first->getId() === $again->getId(), $other->getId() !== $first->getId(), $again->getTitle(), $channels]
        );
    }

    public function testListFiltersPaginationAndCalendarBoundaries(): void
    {
        $user = $this->user();
        for ($index = 0; $index < 21; ++$index) {
            $this->notifications->notify($user, 'test', 'Title '.$index, 'Message', new \DateTimeImmutable(20 === $index ? '2027-04-01' : '2027-03-31'));
        }
        $first = $this->call('GET', '/api/notifications', $user);
        $second = $this->call('GET', '/api/notifications?page=2', $user);
        $search = $this->call('GET', '/api/notifications?query=Title%2020', $user);
        $calendar = $this->call('GET', '/api/notifications/calendar?start=2027-03-31&end=2027-04-01', $user);
        $this->call('GET', '/api/notifications?status=invalid', $user);

        self::assertSame([21, 20, 1, 'Title 20', 1, 20, 422], [$first['total'], count($first['items']), count($second['items']), $first['items'][0]['title'], $search['total'], count($calendar['items']), $this->client->getResponse()->getStatusCode()]);
    }

    public function testAnonymousAccessAndPublicCreationAreUnavailable(): void
    {
        $statuses = [];
        foreach (['/api/notifications', '/api/notifications/unread-count', '/api/notifications/calendar?start=2027-01-01&end=2027-02-01'] as $path) {
            $this->call('GET', $path, null);
            $statuses[] = $this->client->getResponse()->getStatusCode();
        }
        $this->call('POST', '/api/notifications', $this->user());
        $statuses[] = $this->client->getResponse()->getStatusCode();

        self::assertSame([401, 401, 401, 405], $statuses);
    }

    #[DataProvider('leadDays')]
    public function testConfiguredThirtyDayLeadUsesExactDays(string $due, string $notify): void
    {
        $types = static::getContainer()->get(NotificationTypeService::class);
        $rule = $types->configuration(NotificationKind::ContractExpiry);
        self::assertSame($notify, $types->notificationDate($rule, new \DateTimeImmutable($due))->format('Y-m-d'));
    }

    public static function leadDays(): iterable
    {
        yield ['2027-03-31', '2027-03-01'];
        yield ['2028-03-31', '2028-03-01'];
        yield ['2027-05-31', '2027-05-01'];
        yield ['2027-01-31', '2027-01-01'];
    }

    public function testGeneratorNotifiesOnlyActiveUnblockedLawyersAndDoesNotDuplicate(): void
    {
        $lawyer = $this->user(['ROLE_LAWYER']);
        $this->user(['ROLE_LAWYER', 'ROLE_ACCOUNTANT']);
        $this->user(['ROLE_ADMIN']);
        $blocked = $this->user(['ROLE_LAWYER']);
        $blocked->setBlocked(true);
        $inactive = $this->user(['ROLE_LAWYER']);
        $inactive->setActive(false);
        $contract = $this->contract();
        $contract->setIncreaseDate(new \DateTimeImmutable('2027-03-15'));
        $contract->setIncreasePercent('5');
        $this->em->flush();
        $early = $this->generator()->generate(new \DateTimeImmutable('2027-02-12'));
        $indexations = $this->generator()->generate(new \DateTimeImmutable('2027-02-13'));
        $expiries = $this->generator()->generate(new \DateTimeImmutable('2027-03-01'));
        $again = $this->generator()->generate(new \DateTimeImmutable('2027-03-01'));
        $kinds = $this->em->getConnection()->fetchFirstColumn('SELECT kind FROM notifications WHERE user_id = ? ORDER BY id DESC', [$lawyer->getId()]);

        self::assertSame([0, 2, 2, 0, ['contract.expiry', 'contract.indexation']], [$early, $indexations, $expiries, $again, $kinds]);
    }

    #[DataProvider('customExpiryLead')]
    public function testSharedAndCustomExpiryNotifyWithoutDuplicatingCalendarTasks(
        int $customDays,
        int $expectedLawyerNotifications,
    ): void {
        $lawyer = $this->user(['ROLE_LAWYER', 'ROLE_DIRECTOR']);
        $director = $this->user(['ROLE_DIRECTOR']);
        $firstDate = new \DateTimeImmutable('today');
        $secondDate = $firstDate->modify('+25 days');
        $due = $firstDate->modify('+30 days')->format('Y-m-d');
        $contract = $this->contract($due, typeId: 2);
        $rental = $this->contract($due);
        $types = static::getContainer()->get(NotificationTypeService::class);
        $types->save(new NotificationTypeInput('Окончание юрадреса', $customDays, ['ROLE_LAWYER', 'ROLE_DIRECTOR'], true, 2, ContractNotificationEvent::Expiry));
        $calendar = static::getContainer()->get(RoleCalendarService::class);
        $generator = $this->generator();

        self::assertSame(2, $generator->generate($firstDate, $calendar));
        self::assertSame(0, $generator->generate($firstDate, $calendar));
        self::assertSame(0, $generator->generate($secondDate, $calendar));
        self::assertSame(0, $generator->generate($secondDate, $calendar));

        $db = $this->em->getConnection();
        $path = '/contracts/'.$contract->getId();
        $eventIds = $db->fetchFirstColumn(
            "SELECT id FROM role_calendar_events WHERE subject_id = ? AND kind = 'contract.expiry'",
            [$contract->getId()],
        );
        self::assertCount(1, $eventIds);
        $lawyerNotices = array_filter(
            $this->notifications->list($lawyer, new \App\Dto\NotificationListQuery())['items'],
            static fn (array $item): bool => $path === $item['sourcePath'],
        );
        self::assertCount($expectedLawyerNotifications, $lawyerNotices);
        foreach ($lawyerNotices as $notice) {
            self::assertSame('/calendar?event='.$eventIds[0].'&date='.$due, $notice['taskPath']);
        }
        self::assertSame([$path], $db->fetchFirstColumn('SELECT source_path FROM notifications WHERE user_id = ?', [$director->getId()]));
        self::assertSame(1, (int) $db->fetchOne(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND source_path = ?',
            [$lawyer->getId(), '/contracts/'.$rental->getId()],
        ));
    }

    public static function customExpiryLead(): iterable
    {
        yield 'same lead date' => [30, 1];
        yield 'different lead dates' => [5, 2];
    }

    public function testSigningRuleAppliesOnlyToTheSelectedContractType(): void
    {
        $types = static::getContainer()->get(NotificationTypeService::class);
        $calendar = static::getContainer()->get(RoleCalendarService::class);
        $lawyer = $this->user(['ROLE_LAWYER']);
        $types->save(new NotificationTypeInput('Подписать юрадрес', 3, ['ROLE_LAWYER'], true, 2, ContractNotificationEvent::Signing));
        $rental = $this->contract(signed: false);
        $address = $this->contract(typeId: 2, signed: false);
        $signed = $this->contract(typeId: 2);
        foreach ([$rental, $address, $signed] as $contract) {
            $contract->setContractDate(new \DateTimeImmutable('2027-03-01'));
        }
        $this->em->flush();
        $generator = $this->generator();
        self::assertSame(0, $generator->generate(new \DateTimeImmutable('2027-02-25'), $calendar));
        self::assertSame(1, $generator->generate(new \DateTimeImmutable('2027-02-26'), $calendar));
        self::assertSame(0, $generator->generate(new \DateTimeImmutable('2027-02-26'), $calendar));
        $row = $this->notifications->list($lawyer, new \App\Dto\NotificationListQuery())['items'][0];
        $db = $this->em->getConnection();
        $eventId = (int) $db->fetchOne('SELECT id FROM role_calendar_events WHERE event_key = ?', ['contract.signing:'.$address->getId().':2027-03-01']);
        self::assertSame('contract.signing', $row['kind']);
        self::assertSame('/contracts/'.$address->getId(), $row['sourcePath']);
        self::assertSame('/calendar?event='.$eventId.'&date=2027-03-01', $row['taskPath']);
        $path = '/api/contracts/'.$address->getId();
        $signing = [
            'objectId' => $address->getSpace()->getObject()->getId(),
            'renterId' => $address->getRenter()->getId(),
            'contractTypeId' => $address->getContractType()->getId(),
            'contractNum' => $address->getContractNum(),
            'contractDate' => $address->getContractDate()->format('Y-m-d'),
            'expiryDate' => $address->getExpiryDate()->format('Y-m-d'),
            'monthlyPayment' => $address->getMonthlyPayment(),
            'securityPayment' => $address->getSecurityPayment(),
            'isSigned' => true,
        ];
        $preview = $this->call('POST', $path.'/signing-preview', $lawyer, $signing);
        self::assertResponseIsSuccessful();
        $this->call('PUT', $path, $lawyer, [...$signing, 'signingConfirmation' => $preview['confirmation']]);
        self::assertResponseIsSuccessful();
        self::assertSame($lawyer->getId(), (int) $db->fetchOne('SELECT user_id FROM role_calendar_completions WHERE event_id = ?', [$eventId]));
    }

    public function testPeriodicIndexationCreatesRemindersWithoutChangingRent(): void
    {
        $lawyer = $this->user(['ROLE_LAWYER']);
        $contract = $this->contract('2027-12-31');
        $contract->setIncreaseDate(new \DateTimeImmutable('2027-01-31'));
        $contract->setIncreasePercent('5');
        $contract->setIncreaseIntervalMonths(1);
        $this->em->flush();
        $first = $this->generator()->generate(new \DateTimeImmutable('2027-01-29'));
        $second = $this->generator()->generate(new \DateTimeImmutable('2027-03-01'));
        $dates = $this->em->getConnection()->fetchFirstColumn("SELECT due_date FROM notifications WHERE user_id = ? AND kind = 'contract.indexation' ORDER BY due_date", [$lawyer->getId()]);

        self::assertSame([2, 1, ['2027-01-31', '2027-02-28', '2027-03-31'], '100'], [$first, $second, $dates, $contract->getMonthlyPayment()]);
    }

    public function testEffectiveAnnulmentDateReplacesExpiryAndCancelledContractsDoNotNotify(): void
    {
        $this->user(['ROLE_LAWYER']);
        $ending = $this->contract();
        $ending->setAnnulmentDate(new \DateTimeImmutable('2027-03-05'));
        $cancelled = $this->contract();
        $cancelled->setContractDate(new \DateTimeImmutable('2027-03-01'));
        $cancelled->setAnnulmentDate(new \DateTimeImmutable('2027-02-28'));
        $this->em->flush();
        $count = $this->generator()->generate(new \DateTimeImmutable('2027-02-05'));

        self::assertSame([1, ['2027-03-05']], [$count, $this->em->getConnection()->fetchFirstColumn('SELECT due_date FROM notifications')]);
    }

    public function testPersonalRenewalAndStagedDelivery(): void
    {
        $calendar = static::getContainer()->get(\App\Service\RoleCalendarService::class);
        $lawyer = $this->user(['ROLE_LAWYER']);
        $second = $this->user(['ROLE_LAWYER']);
        $other = $this->user();
        $contract = $this->contract();
        $contract->setSigned(true);
        $this->em->flush();
        $generator = new ContractNotificationService($this->em, static::getContainer()->get(ContractService::class), $this->notifications, static::getContainer()->get(\App\Service\NotificationTypeService::class), ['db', 'email', 'push']);
        $today = new \DateTimeImmutable('2027-03-10');
        $generator->generate($today, $calendar);
        $generator->generate($today, $calendar);
        $db = $this->em->getConnection();
        self::assertSame([1, 1, 0], array_map($this->notifications->unreadCount(...), [$lawyer, $second, $other]));
        $row = $this->notifications->list($lawyer, new \App\Dto\NotificationListQuery())['items'][0];
        $id = $db->fetchOne("SELECT id FROM role_calendar_events WHERE subject_id = ? AND kind = 'contract.expiry'", [$contract->getId()]);
        self::assertSame('/contracts/'.$contract->getId(), $row['sourcePath']);
        self::assertSame('/calendar?event='.$id.'&date=2027-03-31', $row['taskPath']);
        $mailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::callback(static function (\Symfony\Component\Mime\Email $message) use ($row): bool {
            return str_contains($message->getTextBody(), 'https://lls.test'.$row['sourcePath'])
                && str_contains($message->getTextBody(), 'https://lls.test'.$row['taskPath']);
        }));
        $email = new \App\Notification\EmailNotificationSender($mailer, true, 'smtp://example.test', 'robot@lls.test', 'https://lls.test');
        $deliveryId = $db->fetchOne("SELECT id FROM notification_deliveries WHERE notification_id = ? AND channel = 'email'", [$row['id']]);
        $email->send($this->em->find(\App\Entity\NotificationDelivery::class, $deliveryId));
        $this->notifications->markAllRead($second);
        self::assertSame(1, $this->notifications->unreadCount($lawyer));
        $calendar->complete(\App\Calendar\CalendarScope::Lawyer, $id, $lawyer);
        self::assertSame(1, $this->notifications->unreadCount($lawyer));
        $this->assertDeliverySequence($row['id']);
    }

    public function testBuildPushSelectsDevicesOfActiveRecipientOnly(): void
    {
        $devices = new \App\Service\PushDeviceService($this->em->getConnection());
        $owner = $this->user();
        $other = $this->user();
        $sessions = [];
        foreach ([$owner, $owner, $other] as $user) {
            $session = new AccessToken($user, bin2hex(random_bytes(32)), new \DateTimeImmutable('+1 hour'));
            $this->em->persist($session);
            $sessions[] = $session;
        }
        $this->em->flush();
        foreach ($sessions as $i => $session) {
            $devices->register($session->getId(), 'test-device-'.$i);
        }
        self::assertEqualsCanonicalizing(['test-device-0', 'test-device-1'], array_values($devices->forActiveUser($owner->getId())));
        $owner->setBlocked(true);
        $this->em->flush();
        self::assertSame([], $devices->forActiveUser($owner->getId()));
        $owner->setBlocked(false);
        $owner->setActive(false);
        $this->em->flush();
        self::assertSame([], $devices->forActiveUser($owner->getId()));
        $owner->setActive(true);
        $this->em->flush();
        $devices->unregister($sessions[0]->getId());
        $devices->register($sessions[2]->getId(), 'test-device-1');
        self::assertSame([], $devices->forActiveUser($owner->getId()));
    }

    public function testFcmSendsBothLinksAndRecognizesExpiredDevice(): void
    {
        $message = $this->notifications->notify(
            $this->user(['ROLE_LAWYER']), 'contract.expiry', 'Private', 'Private details',
            new \DateTimeImmutable('2027-03-31'), '/contracts/34', deduplicationKey: 'personal:99'
        );
        $file = tempnam(sys_get_temp_dir(), 'test-fcm');
        try {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $key);
            file_put_contents($file, json_encode(['type' => 'service_account', 'project_id' => 'test',
                'client_email' => 'robot@example.test', 'private_key' => $key], JSON_THROW_ON_ERROR));
            $responses = new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(200, [], '{"access_token":"fake","expires_in":3600,"token_type":"Bearer"}'),
                new \GuzzleHttp\Psr7\Response(200, [], '{"name":"projects/test/messages/1"}'),
                new \GuzzleHttp\Psr7\Response(200, [], '{}'),
                new \GuzzleHttp\Psr7\Response(200, [], '{"name":"projects/test/messages/2"}'),
                new \GuzzleHttp\Psr7\Response(404, [], '{"error":{"details":[{"errorCode":"UNREGISTERED"}]}}'),
                new \GuzzleHttp\Psr7\Response(503, [], '{}'),
            ]);
            $firebase = new \App\Notification\FirebaseMessaging($file, new \GuzzleHttp\Client(['handler' => $responses]));
            self::assertTrue($firebase->send('test-token', $message));
            $request = $responses->getLastRequest();
            self::assertSame('https://fcm.googleapis.com/v1/projects/test/messages:send', (string) $request->getUri());
            self::assertStringNotContainsString('Private', (string) $request->getBody());
            self::assertSame(['notificationId' => (string) $message->getId(), 'sourcePath' => '/contracts/34',
                'taskPath' => '/calendar?event=99&date=2027-03-31'], json_decode((string) $request->getBody(), true)['message']['data']);
            $revision = str_repeat('a', 40);
            $expected = ['message' => [
                'token' => 'build-device',
                'notification' => ['title' => 'Сборка LLS', 'body' => 'Результат'],
                'android' => ['notification' => ['tag' => 'lls-build-'.$revision]],
            ]];
            foreach ([true, false] as $check) {
                self::assertTrue($firebase->sendBuildResult('build-device', $revision, 'Результат', $check));
                self::assertSame($expected + ($check ? ['validate_only' => true] : []),
                    json_decode((string) $responses->getLastRequest()->getBody(), true, flags: JSON_THROW_ON_ERROR));
            }
            self::assertFalse($firebase->send('expired', $message));
            $this->expectException(\RuntimeException::class);
            $firebase->send('retry', $message);
        } finally {
            unlink($file);
        }
    }

    public function testNoDeviceSkipsPushAndReadStopsEmail(): void
    {
        $this->assertDeliverySequence($this->personalMessage(), noDevice: true);
        $this->assertDeliverySequence($this->personalMessage(), read: true);
    }

    private function personalMessage(): int
    {
        return $this->notifications->notify($this->user(), 'contract.expiry', 'Title', 'Body',
            channels: [NotificationChannel::Db, NotificationChannel::Email, NotificationChannel::Push],
            deduplicationKey: 'personal:123')->getId();
    }

    private function assertDeliverySequence(int $id, bool $noDevice = false, bool $read = false): void
    {
        $db = $this->em->getConnection();
        $push = new class implements NotificationSenderInterface {
            public bool $missing = false;
            public array $ids = [];
            public function channel(): NotificationChannel { return NotificationChannel::Push; }
            public function send(\App\Entity\NotificationDelivery $delivery): void
            {
                if ($this->missing) {
                    throw new \App\Notification\ChannelUnavailable();
                }
                $this->ids[] = $delivery->getNotification()->getId();
            }
        };
        $push->missing = $noDevice;
        $mail = new class implements NotificationSenderInterface {
            public array $ids = [];
            public function channel(): NotificationChannel { return NotificationChannel::Email; }
            public function send(\App\Entity\NotificationDelivery $delivery): void
            {
                $this->ids[] = $delivery->getNotification()->getId();
            }
        };
        $worker = $this->deliveryWorker([$push, $mail]);
        self::assertSame(2, $db->fetchOne("SELECT count(*) FROM notification_deliveries d JOIN notifications n ON n.id = d.notification_id WHERE n.id = ? AND d.next_attempt_at = n.created_at + interval '10 minutes'", [$id]));
        self::assertSame(0, $worker->run()['sent']);
        $db->executeStatement("UPDATE notification_deliveries SET next_attempt_at = '2000-01-01'");
        $worker->run();
        self::assertSame($noDevice ? [] : [$id], $push->ids);
        self::assertSame($noDevice ? [$id] : [], $mail->ids);
        if ($read) {
            $db->executeStatement('UPDATE notifications SET read_at = now() WHERE id = ?', [$id]);
        }
        $db->executeStatement("UPDATE notification_deliveries SET sent_at = now() AT TIME ZONE 'UTC' - interval '11 minutes' WHERE channel = 'push' AND status = 'sent'");
        $worker->run();
        $worker->run();
        self::assertSame($read ? [] : [$id], $mail->ids);
    }

    public function testFailedChannelRetriesIndependentlyAndDeferredPushCanBeResumed(): void
    {
        $user = $this->user();
        $record = $this->notifications->notify($user, 'test', 'Delivery', 'Message', channels: [NotificationChannel::Db, NotificationChannel::Email, NotificationChannel::Push]);
        $email = new class implements NotificationSenderInterface {
            public bool $fail = true;
            public int $sent = 0;

            public function channel(): NotificationChannel { return NotificationChannel::Email; }

            public function send(\App\Entity\NotificationDelivery $delivery): void
            {
                if ($this->fail) { throw new \RuntimeException('Simulated delivery failure'); }
                ++$this->sent;
            }
        };
        $worker = $this->deliveryWorker([$email, static::getContainer()->get(PushNotificationSender::class)]);
        $first = $worker->run();
        $db = $this->em->getConnection();
        $pushAttempts = $db->fetchOne("SELECT attempt_count FROM notification_deliveries WHERE notification_id = ? AND channel = 'push'", [$record->getId()]);
        $db->executeStatement("UPDATE notification_deliveries SET next_attempt_at = '2000-01-01' WHERE notification_id = ?", [$record->getId()]);
        $email->fail = false;
        $second = $worker->run();
        $statuses = $db->fetchAllKeyValue('SELECT channel, status FROM notification_deliveries WHERE notification_id = ? ORDER BY channel', [$record->getId()]);

        self::assertSame(
            [['sent' => 0, 'failed' => 1, 'deferred' => 1], ['sent' => 1, 'failed' => 0, 'deferred' => 0], 0, 1, ['db' => 'sent', 'email' => 'sent', 'push' => 'deferred']],
            [$first, $second, $pushAttempts, $email->sent, $statuses]
        );
    }

    public function testChannelSchedulesArePersonalAndCanBeReset(): void
    {
        $admin = $this->user(['ROLE_ADMIN']);
        $user = $this->user();
        $other = $this->user();

        $common = '/api/settings/notification-channels';
        $personal = '/api/me/notification-channels';
        $this->call('GET', $common, $user);
        self::assertResponseStatusCodeSame(403);
        $this->call('PUT', $common.'/push', $admin, ['schedule' => ['start' => '09:00', 'end' => '16:00', 'enabled' => true]]);
        self::assertResponseStatusCodeSame(204);
        $this->call('PUT', $personal.'/push', $user, ['schedule' => ['start' => '20:00', 'end' => '18:00', 'enabled' => true]]);
        self::assertResponseStatusCodeSame(422);

        $before = array_column($this->call('GET', $personal, $user)['channels'], null, 'channel');
        self::assertSame('09:00', $before['push']['common']['start']);
        self::assertSame('10:00', $before['email']['common']['start']);
        self::assertSame([1, 2, 3, 4, 5], $before['email']['common']['weekdays']);
        self::assertTrue($before['email']['common']['excludeHolidays']);
        self::assertNull($before['push']['personal']);

        $override = ['start' => '20:00', 'end' => '22:00', 'enabled' => false, 'weekdays' => [1, 6], 'excludeHolidays' => false];
        $this->call('PUT', $personal.'/push', $user, ['schedule' => [...$override, 'weekdays' => [1, 1]]]);
        self::assertResponseStatusCodeSame(422);
        $this->call('PUT', $personal.'/push', $user, ['schedule' => $override]);
        self::assertResponseStatusCodeSame(204);
        $saved = array_column($this->call('GET', $personal, $user)['channels'], null, 'channel');
        $isolated = array_column($this->call('GET', $personal, $other)['channels'], null, 'channel');
        self::assertSame($override, $saved['push']['personal']);
        self::assertNull($isolated['push']['personal']);

        $this->call('PUT', $personal.'/push', $user, ['schedule' => ['start' => '19:00', 'end' => '22:00', 'enabled' => false]]);
        self::assertResponseStatusCodeSame(204);
        $legacyUpdate = array_column($this->call('GET', $personal, $user)['channels'], null, 'channel');
        self::assertSame([...$override, 'start' => '19:00'], $legacyUpdate['push']['personal']);

        $this->call('PUT', $personal.'/push', $user, ['schedule' => null]);
        self::assertResponseStatusCodeSame(204);
        $reset = array_column($this->call('GET', $personal, $user)['channels'], null, 'channel');
        self::assertNull($reset['push']['personal']);

        $this->call('PATCH', $personal, $user, ['channels' => [
            ['channel' => 'email', 'schedule' => $override],
            ['channel' => 'db', 'schedule' => $override],
        ]]);
        self::assertResponseStatusCodeSame(404);
        $rolledBack = array_column($this->call('GET', $personal, $user)['channels'], null, 'channel');
        self::assertNull($rolledBack['email']['personal']);

        $this->call('PATCH', $personal, $user, ['channels' => [
            ['channel' => 'email', 'schedule' => $override],
            ['channel' => 'push', 'schedule' => ['start' => '22:00', 'end' => '20:00', 'enabled' => true]],
        ]]);
        self::assertResponseStatusCodeSame(422);
        $invalid = array_column($this->call('GET', $personal, $user)['channels'], null, 'channel');
        self::assertNull($invalid['email']['personal']);

        $this->call('PATCH', $personal, $user, ['channels' => [
            ['channel' => 'email', 'schedule' => $override],
            ['channel' => 'push', 'schedule' => ['start' => '11:00', 'end' => '16:00', 'enabled' => true]],
        ]]);
        self::assertResponseStatusCodeSame(204);
        $updated = array_column($this->call('GET', $personal, $user)['channels'], null, 'channel');
        self::assertSame($override, $updated['email']['personal']);
        self::assertSame('11:00', $updated['push']['personal']['start']);
    }

    public function testDeliveryWaitsForPersonalWindowOnTransferredWorkdayAndSkipsDisabledPush(): void
    {
        $calendarDatabase = $this->createStub(Connection::class);
        $calendarDatabase->method('fetchOne')->willReturn(true);
        $calendarDatabase->method('fetchAssociative')->willReturnCallback(
            static fn (string $query, array $parameters): array => match ($parameters['day']) {
                '02-20' => ['day_off' => false, 'day_override' => '1', 'has_overrides' => true],
                '02-22' => ['day_off' => true, 'day_override' => '0', 'has_overrides' => true],
                default => ['day_off' => true, 'day_override' => null, 'has_overrides' => true],
            },
        );
        $calendar = new ProductionCalendarService($calendarDatabase);
        $user = $this->user();
        $id = $this->notifications->notify(
            $user, 'contract.expiry', 'Title', 'Body',
            channels: [NotificationChannel::Email, NotificationChannel::Push],
            deduplicationKey: 'personal:123',
        )->getId();
        $schedules = static::getContainer()->get(NotificationChannelScheduleService::class);
        $schedules->savePersonal($user, NotificationChannel::Push, new NotificationDeliveryWindow('10:00', '18:00', false));
        $schedules->savePersonal($user, NotificationChannel::Email, new NotificationDeliveryWindow('20:00', '21:00', true, [1]));
        $db = $this->em->getConnection();
        $db->executeStatement("UPDATE notification_deliveries SET next_attempt_at = '2000-01-01' WHERE notification_id = ?", [$id]);
        $sender = new class implements NotificationSenderInterface {
            public function channel(): NotificationChannel { return NotificationChannel::Email; }
            public function send(\App\Entity\NotificationDelivery $delivery): void {}
        };

        // Saturday 20 February follows Monday's schedule. The local window starts at 17:00 UTC.
        self::assertSame(0, $this->deliveryWorker([$sender], '2027-02-22 17:00:00 UTC', $calendar)->run()['sent']);
        self::assertSame(0, $this->deliveryWorker([$sender], '2027-02-20 16:59:59 UTC', $calendar)->run()['sent']);
        self::assertSame(0, $this->deliveryWorker([$sender], '2027-02-20 18:00:00 UTC', $calendar)->run()['sent']);
        self::assertSame(0, $this->deliveryWorker([$sender], '2027-02-27 17:00:00 UTC', $calendar)->run()['sent']);
        self::assertSame(['email' => 0, 'push' => 0], $db->fetchAllKeyValue(
            'SELECT channel, attempt_count FROM notification_deliveries WHERE notification_id = ? ORDER BY channel',
            [$id],
        ));
        $schedules->savePersonal($user, NotificationChannel::Email, new NotificationDeliveryWindow('20:00', '21:00', true, [1], false));
        self::assertSame(0, $this->deliveryWorker([$sender], '2027-02-20 17:00:00 UTC', $calendar)->run()['sent']);
        $schedules->savePersonal($user, NotificationChannel::Email, new NotificationDeliveryWindow('20:00', '21:00', true, [1], true));
        self::assertSame(1, $this->deliveryWorker([$sender], '2027-02-20 17:00:00 UTC', $calendar)->run()['sent']);
        self::assertSame(['email' => 'sent', 'push' => 'pending'], $db->fetchAllKeyValue(
            'SELECT channel, status FROM notification_deliveries WHERE notification_id = ? ORDER BY channel',
            [$id],
        ));
    }

    /** @param list<NotificationSenderInterface> $senders */
    private function deliveryWorker(
        array $senders,
        string $at = '2027-02-20 09:00:00 UTC',
        ?ProductionCalendarService $calendar = null,
    ): NotificationDeliveryService {
        if (null === $calendar) {
            $this->em->getConnection()->executeStatement(
                <<<'SQL'
                    INSERT INTO production_calendar_years (year, days_off) VALUES (2027, '["02-22"]')
                    ON CONFLICT (year) DO UPDATE SET days_off = excluded.days_off
                    SQL,
            );
            $calendar = static::getContainer()->get(ProductionCalendarService::class);
        }

        return new NotificationDeliveryService(
            $this->em,
            new NullLogger(),
            static::getContainer()->get(ServiceSettingsService::class),
            $calendar,
            new MockClock($at),
            $senders,
        );
    }

    public function testWorkerReclaimsExpiredLeaseAndDoesNotClaimLiveLease(): void
    {
        $record = $this->notifications->notify($this->user(), 'test', 'Lease', 'Message', channels: [NotificationChannel::Email]);
        $db = $this->em->getConnection();
        $db->executeStatement("UPDATE notification_deliveries SET status = 'processing', attempt_count = 1, locked_until = '2999-01-01' WHERE notification_id = ?", [$record->getId()]);
        $sender = new class implements NotificationSenderInterface {
            public function channel(): NotificationChannel { return NotificationChannel::Email; }

            public function send(\App\Entity\NotificationDelivery $delivery): void {}
        };
        $worker = $this->deliveryWorker([$sender]);
        $live = $worker->run();
        $db->executeStatement("UPDATE notification_deliveries SET locked_until = '2000-01-01' WHERE notification_id = ?", [$record->getId()]);
        $expired = $worker->run();

        self::assertSame([0, 1, 'sent', 2], [$live['sent'], $expired['sent'], $db->fetchOne('SELECT status FROM notification_deliveries WHERE notification_id = ?', [$record->getId()]), $db->fetchOne('SELECT attempt_count FROM notification_deliveries WHERE notification_id = ?', [$record->getId()])]);
    }
}
