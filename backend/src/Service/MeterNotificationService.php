<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Notification\NotificationChannel;
use App\Notification\NotificationKind;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class MeterNotificationService
{
    /** @param list<string> $channels */
    public function __construct(
        private EntityManagerInterface $em,
        private MeterScheduleService $schedule,
        private NotificationService $notifications,
        private NotificationTypeService $types,
        private ServiceSettingsService $settings,
        #[Autowire('%env(csv:NOTIFICATION_CHANNELS)%')]
        private array $channels,
    ) {
    }

    public function generate(?\DateTimeImmutable $today = null, ?RoleCalendarService $calendar = null): int
    {
        if (!$this->settings->meterReadingsEnabled()) {
            return 0;
        }

        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $type = $this->types->configuration(NotificationKind::MeterReading);
        if (null === $type || !$type->isActive()) {
            return 0;
        }
        $windowEnd = $today->modify('+'.$type->getDays().' days');
        $recipients = null === $calendar ? $this->types->recipients($type) : [];
        if (null === $calendar && [] === $recipients) {
            return 0;
        }

        $channels = null === $calendar
            ? array_map(static fn (string $channel): NotificationChannel => NotificationChannel::from(trim($channel)), $this->channels)
            : [];
        $groups = [];

        for ($month = $today->modify('first day of this month'); $month <= $windowEnd; $month = $month->modify('+1 month')) {
            $records = $this->schedule->missingMonthlyReadings($month);

            foreach ($records as $record) {
                $due = $this->schedule->deadline($month, (int) $record['reading_day']);

                if ($due < $today || $due > $windowEnd || $record['create_date'] > $due->format('Y-m-d')) {
                    continue;
                }

                $key = 'meter.reading:'.$record['object_id'].':'.$due->format('Y-m-d');
                $groups[$key] ??= ['objectId' => (int) $record['object_id'], 'name' => $record['object_name'], 'due' => $due, 'utilities' => []];
                $groups[$key]['utilities'][$record['utility_id']] ??= ['name' => $record['utility_name'], 'count' => 0];
                ++$groups[$key]['utilities'][$record['utility_id']]['count'];
            }
        }

        $created = 0;

        foreach ($groups as $key => $group) {
            $lines = array_map(static fn (array $utility): string => $utility['name'].' — '.$utility['count'], array_values($group['utilities']));
            $title = 'Передача показаний: '.$group['name'];
            $message = 'Объект: '.$group['name'].".\nСрок передачи показаний: ".$group['due']->format('d.m.Y').".\nСчётчики без показаний за ".$group['due']->format('m.Y').":\n".implode("\n", $lines);

            $path = '/objects/'.$group['objectId'];
            if (null !== $calendar) {
                $created += $calendar->publish(
                    CalendarScope::Technician,
                    $key,
                    NotificationKind::MeterReading->code(),
                    'object',
                    $group['objectId'],
                    $this->notifications->calendarReminder(NotificationKind::MeterReading->code(), $title, $message, $group['due'], $path),
                );
                continue;
            }

            foreach ($recipients as $recipient) {
                if (false !== $this->em->getConnection()->fetchOne('SELECT id FROM notifications WHERE user_id = ? AND deduplication_key = ?', [$recipient->getId(), $key])) {
                    continue;
                }

                $this->notifications->notify(
                    $recipient,
                    'meter.reading',
                    $title,
                    $message,
                    $group['due'],
                    $path,
                    $channels,
                    $key,
                );
                ++$created;
            }
        }

        return $created;
    }
}
