<?php

declare(strict_types=1);

namespace App\Entity;

enum ContractUtilityPayment: string
{
    case Agent = 'agent';
    case Variable = 'variable';
    case Independent = 'independent';
    case NotAccrued = 'not_accrued';

    /** @return list<self> */
    public static function accrualMethods(): array
    {
        return [self::Agent, self::Variable];
    }

    public function requiresAccrual(): bool
    {
        return in_array($this, self::accrualMethods(), true);
    }
}
