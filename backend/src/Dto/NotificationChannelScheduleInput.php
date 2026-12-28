<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class NotificationChannelScheduleInput
{
    public function __construct(
        #[Assert\Valid]
        public ?NotificationDeliveryWindow $schedule,
    ) {
    }
}
