<?php

declare(strict_types=1);

namespace App\Entity;

enum ContractPaymentOrder: string
{
    case Advance = 'advance';
    case Credit = 'credit';
}
