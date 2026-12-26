<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

final class MeterVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [
            'METER_EDIT',
            'METER_READING_EDIT',
            'METER_INSTALL',
            'METER_VERIFICATION_DASHBOARD_VIEW',
            'SUPPLIER_CONTRACT_METER_DETACH',
        ], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        $roles = $user->getRoles();
        if ('SUPPLIER_CONTRACT_METER_DETACH' === $attribute && in_array(Role::Director->value, $roles, true)) {
            return true;
        }

        return 'METER_EDIT' !== $attribute && in_array(Role::Technician->value, $roles, true);
    }
}
