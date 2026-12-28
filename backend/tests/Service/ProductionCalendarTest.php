<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Notification\ProductionCalendar;
use App\Service\ProductionCalendarService;
use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ProductionCalendarTest extends TestCase
{
    public function testImportKeepsTransferredWorkdayAndStoresDayOff(): void
    {
        $json = $this->document();
        $calendar = ProductionCalendar::fromXmlCalendar(2027, $json);
        self::assertNotContains('02-20', $calendar->daysOff);
        self::assertContains('02-22', $calendar->daysOff);
        self::assertContains('01-01', $calendar->daysOff);
        self::assertSame(1, $calendar->deliveryOverrides['02-20']);
        self::assertSame(0, $calendar->deliveryOverrides['02-22']);
        self::assertArrayNotHasKey('02-21', $calendar->deliveryOverrides);

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(true);
        $connection->expects(self::once())->method('executeStatement')->with(
            self::stringContains('delivery_overrides = excluded.delivery_overrides'),
            [
                2027,
                json_encode($calendar->daysOff, JSON_THROW_ON_ERROR),
                json_encode((object) $calendar->deliveryOverrides, JSON_THROW_ON_ERROR),
            ],
        );
        $client = new Client(['handler' => new MockHandler([new Response(200, [], $json)])]);

        self::assertTrue((new ProductionCalendarService($connection, $client))->refresh(2027));
    }

    public function testUnavailableOrInvalidYearCannotReplaceStoredCalendar(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeStatement');

        $client = new Client(['handler' => new MockHandler([new Response(404), new Response(200, [], $this->document())])]);
        $service = new ProductionCalendarService($connection, $client);
        self::assertFalse($service->refresh(2028));
        $this->expectException(\UnexpectedValueException::class);
        $service->refresh(2028);
    }

    public function testCalendarWeekdayDistinguishesOrdinaryWeekendsAndHolidays(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(true);
        $connection->method('fetchAssociative')->willReturnCallback(
            static fn (string $query, array $parameters): array => match ($parameters['day']) {
                '02-20' => ['day_off' => false, 'day_override' => '1', 'has_overrides' => true],
                '02-22' => ['day_off' => true, 'day_override' => '0', 'has_overrides' => true],
                '05-01' => ['day_off' => true, 'day_override' => null, 'has_overrides' => false],
                default => ['day_off' => true, 'day_override' => null, 'has_overrides' => true],
            },
        );

        $calendar = new ProductionCalendarService($connection);
        $transferred = $calendar->deliveryDay(new \DateTimeImmutable('2027-02-19 21:00 UTC'));
        self::assertSame(6, $transferred->weekday);
        self::assertSame(1, $transferred->calendarWeekday);
        self::assertNull($calendar->deliveryDay(new \DateTimeImmutable('2027-02-22 12:00 UTC'))->calendarWeekday);
        self::assertSame(6, $calendar->deliveryDay(new \DateTimeImmutable('2027-02-27 12:00 UTC'))->calendarWeekday);
        self::assertNull($calendar->deliveryDay(new \DateTimeImmutable('2027-05-01 12:00 UTC'))->calendarWeekday);
    }

    private function document(): string
    {
        $months = [];
        foreach (range(1, 12) as $month) {
            $months[] = ['month' => $month, 'days' => 2 === $month ? '20*,21,22+,23' : '1'];
        }

        return json_encode([
            'year' => 2027,
            'months' => $months,
            'transitions' => [['from' => '02.20', 'to' => '02.22']],
            'statistic' => ['holidays' => 14, 'workdays' => 351],
        ], JSON_THROW_ON_ERROR);
    }
}
