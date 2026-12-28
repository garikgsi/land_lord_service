<?php

declare(strict_types=1);

namespace App\Notification;

final readonly class ProductionCalendar
{
    public const TIMEZONE = 'Europe/Moscow';

    // Federal holidays that can coincide with a regular weekend (Labour Code, article 112).
    private const FEDERAL_HOLIDAYS = [
        '01-01', '01-02', '01-03', '01-04', '01-05', '01-06', '01-07', '01-08',
        '02-23', '03-08', '05-01', '05-09', '06-12', '11-04',
    ];

    /**
     * @param list<string>      $daysOff           Dates in MM-DD format
     * @param array<string,int> $deliveryOverrides MM-DD mapped to 0 for holidays or to the replaced ISO weekday
     */
    private function __construct(public int $year, public array $daysOff, public array $deliveryOverrides)
    {
    }

    public static function fromXmlCalendar(int $year, string $json): self
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (($data['year'] ?? null) !== $year || !is_array($data['months'] ?? null) || 12 !== count($data['months'])) {
            throw new \UnexpectedValueException('Некорректный год или состав месяцев в календаре.');
        }

        $daysOff = [];
        $overrides = [];
        $months = [];
        foreach ($data['months'] as $entry) {
            $month = $entry['month'] ?? null;
            $days = $entry['days'] ?? null;
            if (!is_int($month) || $month < 1 || $month > 12 || isset($months[$month]) || !is_string($days)) {
                throw new \UnexpectedValueException('Некорректный месяц в календаре.');
            }

            $months[$month] = true;
            $seen = [];
            foreach (explode(',', $days) as $day) {
                if (!preg_match('/^([1-9][0-9]?)([+*]?)$/D', $day, $parts)
                    || !checkdate($month, (int) $parts[1], $year)
                    || isset($seen[$parts[1]])) {
                    throw new \UnexpectedValueException('Некорректная дата в календаре.');
                }

                $seen[$parts[1]] = true;
                // The source lists all days off and also marks short working days with "*".
                if ('*' === $parts[2]) {
                    continue;
                }

                $key = sprintf('%02d-%02d', $month, (int) $parts[1]);
                $daysOff[] = $key;
                if ('+' === $parts[2] || self::isOfficialDayOff($key, self::weekday($year, $key))) {
                    $overrides[$key] = 0;
                }
            }
        }

        $daysInYear = checkdate(2, 29, $year) ? 366 : 365;
        if (!in_array('01-01', $daysOff, true)
            || count($daysOff) !== ($data['statistic']['holidays'] ?? null)
            || $daysInYear - count($daysOff) !== ($data['statistic']['workdays'] ?? null)) {
            throw new \UnexpectedValueException('Число рабочих и выходных дней в календаре не совпадает с итогами.');
        }

        if (!is_array($data['transitions'] ?? null)) {
            throw new \UnexpectedValueException('В календаре отсутствует список переносов.');
        }

        foreach ($data['transitions'] as $transition) {
            $from = self::parseTransitionDate($year, $transition['from'] ?? null);
            $to = self::parseTransitionDate($year, $transition['to'] ?? null);
            if (!in_array($to, $daysOff, true)) {
                throw new \UnexpectedValueException('Перенесённый выходной отсутствует в списке нерабочих дней.');
            }
            $overrides[$to] = 0;
            if (!in_array($from, $daysOff, true)) {
                $overrides[$from] = self::weekday($year, $to);
            }
        }

        sort($daysOff);
        ksort($overrides);

        return new self($year, $daysOff, $overrides);
    }

    /** Classifies a date already marked as non-working by the source. */
    public static function isOfficialDayOff(string $date, int $weekday): bool
    {
        return $weekday <= 5 || in_array($date, self::FEDERAL_HOLIDAYS, true);
    }

    private static function parseTransitionDate(int $year, mixed $date): string
    {
        if (!is_string($date) || !preg_match('/^([0-9]{2})\.([0-9]{2})$/D', $date, $parts)
            || !checkdate((int) $parts[1], (int) $parts[2], $year)) {
            throw new \UnexpectedValueException('Некорректная дата переноса в календаре.');
        }

        return $parts[1].'-'.$parts[2];
    }

    private static function weekday(int $year, string $date): int
    {
        return (int) (new \DateTimeImmutable($year.'-'.$date, new \DateTimeZone(self::TIMEZONE)))->format('N');
    }
}
