<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\User;
use App\Security\Role;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

enum CalendarScope: string
{
    case All = 'all';
    case Lawyer = 'lawyer';
    case Technician = 'technician';
    case Accountant = 'accountant';
    case Personal = 'personal';

    public function label(): string
    {
        return match ($this) {
            self::All => 'Все',
            self::Lawyer => 'Юрист',
            self::Technician => 'Технарь',
            self::Accountant => 'Бухгалтер',
            self::Personal => 'Личный',
        };
    }

    public function allows(User $user): bool
    {
        if (in_array($this, [self::All, self::Personal], true) || $user->isAdmin() || in_array(Role::Director->value, $user->getRoles(), true)) {
            return true;
        }

        $role = match ($this) {
            self::Lawyer => Role::Lawyer,
            self::Technician => Role::Technician,
            self::Accountant => Role::Accountant,
            self::All, self::Personal => throw new \LogicException('The selected calendar has no role.'),
        };

        return in_array($role->value, $user->getRoles(), true);
    }

    /** @return list<string> */
    public static function availableRoles(User $user): array
    {
        $roles = [self::Lawyer, self::Technician, self::Accountant];

        return array_values(array_map(
            static fn (self $scope): string => $scope->value,
            array_filter($roles, static fn (self $scope): bool => $scope->allows($user)),
        ));
    }

    public function requireAccess(User $user): void
    {
        if (!$this->allows($user)) {
            throw new AccessDeniedHttpException('Этот календарь недоступен.');
        }
    }
}
