<?php

declare(strict_types=1);

namespace App\Entity;

enum ContractUtilityPayment: string
{
    case Agent = 'agent';
    case Variable = 'variable';
    case Independent = 'independent';
}
