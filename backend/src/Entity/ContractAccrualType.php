<?php

declare(strict_types=1);

namespace App\Entity;

enum ContractAccrualType: string
{
    case Rent = 'rent';
    case Utility = 'utility';
    case SecurityDeposit = 'securityDeposit';

    public static function classify(bool $isSecurityDeposit, ?UtilityAccrualStatus $utilityStatus): self
    {
        return match (true) {
            null !== $utilityStatus => self::Utility,
            $isSecurityDeposit => self::SecurityDeposit,
            default => self::Rent,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Rent => 'Аренда',
            self::Utility => 'Коммуналка',
            self::SecurityDeposit => 'Обеспечительный платёж',
        };
    }
}
