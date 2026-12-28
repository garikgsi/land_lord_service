<?php

declare(strict_types=1);

namespace App\Notification;

final readonly class NotificationDeliveryDay
{
    public function __construct(
        public int $weekday,
        public ?int $calendarWeekday,
        public bool $unmappedWorkingWeekend = false,
    ) {
    }
}
