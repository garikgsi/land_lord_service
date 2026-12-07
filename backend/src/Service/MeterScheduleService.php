<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Meter;
use App\Notification\NotificationKind;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MeterScheduleService
{
    public function __construct(private EntityManagerInterface $em, private NotificationTypeService $types)
    {
    }

    public function deadline(\DateTimeImmutable $month, int $day): \DateTimeImmutable
    {
        return $month->setTime(0, 0)->setDate((int) $month->format('Y'), (int) $month->format('n'), min($day, (int) $month->format('t')));
    }

    public function missingMonthlyReadings(\DateTimeImmutable $month, ?int $objectId = null): array
    {
        $start = $month->modify('first day of this month');
        $query = <<<'SQL'
            SELECT m.id, m.create_date, COALESCE(m.reading_day, o.reading_day) AS reading_day,
                   o.id AS object_id, o.name AS object_name, u.id AS utility_id, u.name AS utility_name
            FROM meters m
            JOIN unities u ON u.id = m.utility_id
            LEFT JOIN object_meters om ON om.meter_id = m.id
            LEFT JOIN space_meters sm ON sm.meter_id = m.id
            LEFT JOIN spaces s ON s.id = sm.space_id
            JOIN objects o ON o.id = COALESCE(om.object_id, s.object_id)
            WHERE NOT m.is_deleted AND NOT o.is_deleted AND (s.id IS NULL OR NOT s.is_deleted)
              AND NOT EXISTS (
                SELECT 1 FROM meter_readings r
                WHERE r.meter_id = m.id AND r.meter_reading_date >= ? AND r.meter_reading_date < ?
              )
            SQL;
        $params = [$start->format('Y-m-d'), $start->modify('+1 month')->format('Y-m-d')];
        if (null !== $objectId) {
            $query .= ' AND o.id = ?';
            $params[] = $objectId;
        }

        return $this->em->getConnection()->fetchAllAssociative($query.' ORDER BY o.id, u.name, u.id, m.id', $params);
    }

    public function groupIsComplete(int $objectId, \DateTimeImmutable $due): bool
    {
        foreach ($this->missingMonthlyReadings($due, $objectId) as $record) {
            if ($this->deadline($due, (int) $record['reading_day']) == $due && $record['create_date'] <= $due->format('Y-m-d')) {
                return false;
            }
        }

        return true;
    }

    public function submission(Meter $meter, \DateTimeImmutable $month, int $day): array
    {
        $start = $month->modify('first day of this month')->setTime(0, 0);
        $date = $this->em->getConnection()->fetchOne('SELECT MIN(meter_reading_date) FROM meter_readings WHERE meter_id = ? AND meter_reading_date >= ? AND meter_reading_date < ?', [$meter->getId(), $start->format('Y-m-d'), $start->modify('+1 month')->format('Y-m-d')]);
        $submitted = false !== $date && null !== $date;

        return ['submitted' => $submitted, 'late' => $submitted && substr($date, 0, 10) > $this->deadline($month, $day)->format('Y-m-d')];
    }

    public function state(Meter $meter, ?array $installation, ?\DateTimeImmutable $today = null): array
    {
        if (null === $installation) {
            return ['effectiveReadingDay' => null, 'readingDueDate' => null, 'nextReadingDueDate' => null, 'readingRequired' => false, 'readingOverdue' => false, 'readingSubmitted' => false, 'readingSubmittedLate' => false, 'readingAttention' => false];
        }
        $today ??= new \DateTimeImmutable('today');
        $month = $today->modify('first day of this month');
        $day = $meter->getReadingDay() ?? $installation['object']['readingDay'];
        $due = $this->deadline($month, $day);
        $submission = $this->submission($meter, $month, $day);
        $submitted = $submission['submitted'];
        $type = $this->types->configuration(NotificationKind::MeterReading);

        return [
            'effectiveReadingDay' => $day, 'readingDueDate' => $due->format('Y-m-d'),
            'nextReadingDueDate' => $this->deadline($submitted ? $month->modify('+1 month') : $month, $day)->format('Y-m-d'),
            'readingAttention' => !$submitted && null !== $type && $type->isActive() && $meter->getCreateDate() <= $due && $today >= $this->types->notificationDate($type, $due),
            'readingRequired' => !$submitted, 'readingOverdue' => !$submitted && $today > $due, 'readingSubmitted' => $submitted, 'readingSubmittedLate' => $submission['late'],
        ];
    }
}
