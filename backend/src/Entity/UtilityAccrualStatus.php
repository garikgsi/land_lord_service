<?php

declare(strict_types=1);

namespace App\Entity;

enum UtilityAccrualStatus: string
{
    case Unpaid = 'unpaid';
    case Partial = 'partial';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
}
