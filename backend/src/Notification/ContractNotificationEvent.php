<?php

declare(strict_types=1);

namespace App\Notification;

enum ContractNotificationEvent: string
{
    case Expiry = 'contract.expiry';
    case Signing = 'contract.signing';
    case Indexation = 'contract.indexation';
}
