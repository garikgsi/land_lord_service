<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Entity\Meter;
use App\Entity\NotificationType;
use App\Notification\NotificationChannel;
use App\Notification\NotificationKind;
use App\Notification\ProductionCalendar;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class MeterCalendarService
{
    /** @param list<string> $channels */
    public function __construct(
        private EntityManagerInterface $em,
        private MeterInstallationService $installations,
        private MeterScheduleService $schedule,
        private ServiceSettingsService $settings,
        private NotificationTypeService $types,
        private NotificationService $notifications,
        #[Autowire('%env(csv:NOTIFICATION_CHANNELS)%')]
        private array $channels,
    ) {
    }

    public function publishVerifications(RoleCalendarService $calendar, NotificationType $type, ?\DateTimeImmutable $today = null): int
    {
        if (!$type->isActive()) {
            return 0;
        }

        $today ??= new \DateTimeImmutable('today', new \DateTimeZone(ProductionCalendar::TIMEZONE));
        $from = $today->format('Y-m-d');
        // Meter dates use a four-digit year, even when the reminder window is unusually large.
        $lastMeterDate = new \DateTimeImmutable('9999-12-31', $today->getTimezone());
        $until = min($today->modify('+'.$type->getDays().' days'), $lastMeterDate)->format('Y-m-d');
        $meters = $this->em->getRepository(Meter::class)->createQueryBuilder('m')
            ->andWhere('m.nextVerificationDate BETWEEN :from AND :until')
            ->setParameter('from', $from)->setParameter('until', $until)
            ->getQuery()->getResult();
        if ([] === $meters) {
            return 0;
        }

        $kind = NotificationKind::MeterVerification->code();
        $recipients = $this->types->recipients($type);
        $channels = array_map(static fn (string $channel): NotificationChannel => NotificationChannel::from(trim($channel)), $this->channels);
        $db = $this->em->getConnection();
        $created = 0;

        foreach ($meters as $meter) {
            $created += $db->transactional(function () use ($db, $calendar, $meter, $from, $until, $kind, $recipients, $channels): int {
                $this->em->refresh($meter, LockMode::PESSIMISTIC_WRITE);
                $due = $meter->getNextVerificationDate();
                $date = $due->format('Y-m-d');
                if ($meter->isDeleted() || $date < $from || $date > $until || null === ($place = $this->installations->present($meter))) {
                    return 0;
                }

                $event = $this->verificationEvent($meter, $this->eventDetails($meter, $place));
                $key = $kind.':'.$meter->getId().':'.$date;
                $id = $calendar->publishNew(CalendarScope::Technician, $key, $kind, 'meter', $meter->getId(), $event);
                $isNew = null !== $id;
                $id ??= $calendar->pendingPublication($key)['id'] ?? null;
                if (null === $id) {
                    return 0;
                }

                $notificationKey = 'personal:'.$id;
                $message = $event['summary'].".\nСрок следующей поверки: ".$due->format('d.m.Y').'.';
                foreach ($recipients as $recipient) {
                    if (!$isNew && false !== $db->fetchOne(
                        'SELECT id FROM notifications WHERE user_id = ? AND deduplication_key = ?',
                        [$recipient->getId(), $notificationKey],
                    )) {
                        continue;
                    }

                    $this->notifications->notify($recipient, $kind, $event['title'], $message, $due, $event['url'], $channels, $notificationKey);
                }

                return (int) $isNew;
            });
        }

        return $created;
    }

    public function list(\DateTimeImmutable $start, \DateTimeImmutable $end, bool $includeReadings = true): array
    {
        $events = [];
        $readingsEnabled = $includeReadings && $this->settings->meterReadingsEnabled();

        foreach ($this->em->getRepository(Meter::class)->findAll() as $meter) {
            $place = $this->installations->present($meter);

            if (null === $place) {
                continue;
            }

            $details = $this->eventDetails($meter, $place);

            for ($month = $start->modify('first day of this month'); $readingsEnabled && $month < $end; $month = $month->modify('+1 month')) {
                $due = $this->schedule->deadline($month, $meter->getReadingDay() ?? $place['object']['readingDay']);

                if ($due < $start || $due >= $end || $due < $meter->getCreateDate()) {
                    continue;
                }

                $submission = $this->schedule->submission($meter, $month, $meter->getReadingDay() ?? $place['object']['readingDay']);
                $title = $submission['late'] ? 'Показания переданы с просрочкой: ' : ($submission['submitted'] ? 'Показания переданы: ' : 'Передать показания: ');
                $color = $submission['late'] ? '#d63939' : ($submission['submitted'] ? '#2fb344' : '#f59f00');
                $events[] = [
                    'id' => 'meter-reading-'.$meter->getId().'-'.$due->format('Y-m'), 'title' => $title.$details['summary'],
                    'start' => $due->format('Y-m-d'), 'color' => $color,
                    'category' => 'meter-reading',
                    'calendarLabel' => ['text' => 'Передать показания'] + $details['calendarLabel'],
                    'description' => 'Ежемесячная передача показаний счётчика.',
                    'status' => $submission['late'] ? 'submitted-late' : ($submission['submitted'] ? 'submitted' : 'pending'),
                ] + $details;
            }

            $due = $meter->getNextVerificationDate();
            if ($due >= $start && $due < $end) {
                $events[] = $this->verificationEvent($meter, $details);
            }
        }

        return $events;
    }

    /** @return array{summary: string, allDay: true, url: string, calendarLabel: array{communication: string, objectName: string}, links: list<array{path: string, label: string}>} */
    private function eventDetails(Meter $meter, array $place): array
    {
        $communication = $meter->getUtility()->getName();
        $meterLabel = $communication.' · '.($meter->getSerialNumber() ?? '#'.$meter->getId());
        $url = '/meters/'.$meter->getId();
        $links = [
            ['path' => $url, 'label' => $meterLabel],
            ['path' => '/objects/'.$place['object']['id'], 'label' => $place['object']['name']],
        ];
        if ('space' === $place['type']) {
            $links[] = ['path' => '/spaces/'.$place['id'], 'label' => $place['name']];
        }

        return [
            'summary' => $meterLabel.' · '.$place['name'],
            'allDay' => true,
            'url' => $url,
            'calendarLabel' => ['communication' => $communication, 'objectName' => $place['object']['name']],
            'links' => $links,
        ];
    }

    private function verificationEvent(Meter $meter, array $details): array
    {
        return [
            'id' => 'meter-verification-'.$meter->getId(),
            'title' => 'Поверка: '.$details['summary'],
            'start' => $meter->getNextVerificationDate()->format('Y-m-d'),
            'color' => '#d63939',
            'category' => 'meter-verification',
            'calendarLabel' => ['text' => 'Поверить счетчик'] + $details['calendarLabel'],
            'description' => 'Срок следующей поверки счётчика.',
        ] + $details;
    }
}
