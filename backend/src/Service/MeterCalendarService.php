<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Entity\Meter;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MeterCalendarService
{
    public function __construct(
        private EntityManagerInterface $em,
        private MeterInstallationService $installations,
        private MeterScheduleService $schedule,
        private MeterVerificationService $verifications,
        private ServiceSettingsService $settings,
    ) {
    }

    public function publishVerifications(RoleCalendarService $calendar): int
    {
        $range = $this->em->getConnection()->fetchAssociative(
            'SELECT MIN(next_verification_date) AS start, MAX(next_verification_date) AS end FROM meters WHERE NOT is_deleted',
        );
        if (null === $range['start']) {
            return 0;
        }

        $count = 0;
        $start = new \DateTimeImmutable($range['start']);
        $end = new \DateTimeImmutable($range['end'])->modify('+1 day');
        foreach ($this->list($start, $end, includeReadings: false) as $event) {
            $meterId = (int) substr($event['url'], strlen('/meters/'));
            $count += $calendar->publish(
                CalendarScope::Technician,
                'meter.verification:'.$meterId.':'.$event['start'],
                'meter.verification',
                'meter',
                $meterId,
                $event,
            );
        }

        return $count;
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

            $communication = $meter->getUtility()->getName();
            $meterLabel = $communication.' · '.($meter->getSerialNumber() ?? '#'.$meter->getId());
            $calendarDetails = ['communication' => $communication, 'objectName' => $place['object']['name']];
            $label = $meterLabel.' · '.$place['name'];
            $url = '/meters/'.$meter->getId();
            $links = [
                ['path' => $url, 'label' => $meterLabel],
                ['path' => '/objects/'.$place['object']['id'], 'label' => $place['object']['name']],
            ];
            if ('space' === $place['type']) {
                $links[] = ['path' => '/spaces/'.$place['id'], 'label' => $place['name']];
            }

            for ($month = $start->modify('first day of this month'); $readingsEnabled && $month < $end; $month = $month->modify('+1 month')) {
                $due = $this->schedule->deadline($month, $meter->getReadingDay() ?? $place['object']['readingDay']);

                if ($due < $start || $due >= $end || $due < $meter->getCreateDate()) {
                    continue;
                }

                $submission = $this->schedule->submission($meter, $month, $meter->getReadingDay() ?? $place['object']['readingDay']);
                $title = $submission['late'] ? 'Показания переданы с просрочкой: ' : ($submission['submitted'] ? 'Показания переданы: ' : 'Передать показания: ');
                $color = $submission['late'] ? '#d63939' : ($submission['submitted'] ? '#2fb344' : '#f59f00');
                $events[] = [
                    'id' => 'meter-reading-'.$meter->getId().'-'.$due->format('Y-m'), 'title' => $title.$label,
                    'start' => $due->format('Y-m-d'), 'allDay' => true, 'url' => $url, 'color' => $color,
                    'category' => 'meter-reading', 'summary' => $label,
                    'calendarLabel' => ['text' => 'Передать показания'] + $calendarDetails,
                    'description' => 'Ежемесячная передача показаний счётчика.', 'links' => $links,
                    'status' => $submission['late'] ? 'submitted-late' : ($submission['submitted'] ? 'submitted' : 'pending'),
                ];
            }

            $state = $this->verifications->state($meter);
            $due = new \DateTimeImmutable($state['nextVerificationDate']);

            if ($due >= $start && $due < $end) {
                $events[] = [
                    'id' => 'meter-verification-'.$meter->getId(), 'title' => 'Поверка: '.$label,
                    'start' => $due->format('Y-m-d'), 'allDay' => true, 'url' => $url, 'color' => '#d63939',
                    'category' => 'meter-verification', 'summary' => $label,
                    'calendarLabel' => ['text' => 'Поверить счетчик'] + $calendarDetails,
                    'description' => 'Срок следующей поверки счётчика.', 'links' => $links,
                ];
            }
        }

        return $events;
    }
}
