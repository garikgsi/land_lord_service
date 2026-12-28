<?php

declare(strict_types=1);

namespace App\Service;

use App\Notification\NotificationDeliveryDay;
use App\Notification\ProductionCalendar;
use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;

final readonly class ProductionCalendarService
{
    public function __construct(
        private Connection $connection,
        private Client $client = new Client(['connect_timeout' => 3, 'timeout' => 10, 'allow_redirects' => false]),
    ) {
    }

    public function isAvailable(): bool
    {
        return (bool) $this->connection->fetchOne("SELECT to_regclass('production_calendar_years') IS NOT NULL");
    }

    public function deliveryDay(\DateTimeImmutable $day): ?NotificationDeliveryDay
    {
        if (!$this->isAvailable()) {
            return null;
        }

        $local = $day->setTimezone(new \DateTimeZone(ProductionCalendar::TIMEZONE));
        $date = $local->format('m-d');
        $weekday = (int) $local->format('N');
        // Read the optional field before the migration and until the next successful import.
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT jsonb_exists(days_off, :day) AS day_off,
                       to_jsonb(calendar)->'delivery_overrides'->>:day AS day_override,
                       to_jsonb(calendar)->>'delivery_overrides' IS NOT NULL AS has_overrides
                FROM production_calendar_years calendar WHERE year = :year
                SQL,
            ['day' => $date, 'year' => (int) $local->format('Y')],
        );

        if (false === $row) {
            return new NotificationDeliveryDay($weekday, null);
        }

        if (null !== $row['day_override']) {
            $override = (int) $row['day_override'];

            return new NotificationDeliveryDay($weekday, $override ?: null);
        }

        if ($row['day_off'] && ProductionCalendar::isOfficialDayOff($date, $weekday)) {
            return new NotificationDeliveryDay($weekday, null);
        }

        if ($weekday > 5 && !$row['day_off'] && !$row['has_overrides']) {
            return new NotificationDeliveryDay($weekday, null, unmappedWorkingWeekend: true);
        }

        return new NotificationDeliveryDay($weekday, $weekday);
    }

    public function hasYear(int $year): bool
    {
        return (bool) $this->connection->fetchOne('SELECT 1 FROM production_calendar_years WHERE year = ?', [$year]);
    }

    /** Returns false when the source has not yet published this year. */
    public function refresh(int $year): bool
    {
        $response = $this->client->get("https://xmlcalendar.ru/data/ru/$year/calendar.json", ['http_errors' => false]);
        if (404 === $response->getStatusCode()) {
            return false;
        }
        if (200 !== $response->getStatusCode()) {
            throw new \RuntimeException(sprintf('XMLCalendar вернул HTTP %d.', $response->getStatusCode()));
        }

        $calendar = ProductionCalendar::fromXmlCalendar($year, (string) $response->getBody());
        $daysOff = json_encode($calendar->daysOff, JSON_THROW_ON_ERROR);
        $hasOverrides = (bool) $this->connection->fetchOne(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM pg_attribute WHERE attrelid = to_regclass('production_calendar_years')
                    AND attname = 'delivery_overrides' AND NOT attisdropped
            )
            SQL);
        if ($hasOverrides) {
            $this->connection->executeStatement(
                <<<'SQL'
                    INSERT INTO production_calendar_years (year, days_off, delivery_overrides)
                    VALUES (?, CAST(? AS jsonb), CAST(? AS jsonb))
                    ON CONFLICT (year) DO UPDATE SET days_off = excluded.days_off, delivery_overrides = excluded.delivery_overrides
                    WHERE (production_calendar_years.days_off, production_calendar_years.delivery_overrides)
                          IS DISTINCT FROM (excluded.days_off, excluded.delivery_overrides)
                    SQL,
                [$calendar->year, $daysOff, json_encode((object) $calendar->deliveryOverrides, JSON_THROW_ON_ERROR)],
            );
        } else {
            $this->connection->executeStatement(
                <<<'SQL'
                    INSERT INTO production_calendar_years (year, days_off) VALUES (?, CAST(? AS jsonb))
                    ON CONFLICT (year) DO UPDATE SET days_off = excluded.days_off
                    WHERE production_calendar_years.days_off IS DISTINCT FROM excluded.days_off
                    SQL,
                [$calendar->year, $daysOff],
            );
        }

        return true;
    }
}
