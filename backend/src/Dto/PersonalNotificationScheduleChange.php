<?php

declare(strict_types=1);

namespace App\Dto;

use App\Notification\NotificationChannel;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class PersonalNotificationScheduleChange
{
    public function __construct(
        public NotificationChannel $channel,
        #[Assert\Valid]
        public ?NotificationDeliveryWindow $schedule,
    ) {
    }
}
