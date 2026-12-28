<?php

declare(strict_types=1);

namespace App\Dto;

use App\Notification\NotificationChannel;

final readonly class NotificationChannelSchedule
{
    public function __construct(
        public NotificationChannel $channel,
        public string $label,
        public NotificationDeliveryWindow $common,
        public ?NotificationDeliveryWindow $personal,
    ) {
    }
}
