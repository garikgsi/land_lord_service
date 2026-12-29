<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

final class ObjectTaxVoter extends Voter
{
    public const CREATE_TYPE = 'OBJECT_EXPENSE_TYPE_CREATE';
    public const EDIT_TYPE = 'OBJECT_EXPENSE_TYPE_EDIT';
    public const LINK = 'OBJECT_EXPENSE_LINK';
    public const EDIT_LINK = 'OBJECT_EXPENSE_LINK_EDIT';
    public const UNLINK = 'OBJECT_EXPENSE_UNLINK';
    public const POST = 'OBJECT_EXPENSE_POST';
    public const DELETE_PAYMENT = 'OBJECT_EXPENSE_PAYMENT_DELETE';
    public const VIEW_REPORT = 'OBJECT_EXPENSE_VIEW_REPORT';
    public const MANAGE_FILES = 'OBJECT_EXPENSE_FILES_MANAGE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::CREATE_TYPE, self::EDIT_TYPE, self::LINK, self::EDIT_LINK, self::UNLINK, self::POST, self::DELETE_PAYMENT, self::VIEW_REPORT, self::MANAGE_FILES], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User) {
            return false;
        }
        $roles = $user->getRoles();
        $director = in_array(Role::Director->value, $roles, true);
        $accountant = in_array(Role::Accountant->value, $roles, true);
        if (self::VIEW_REPORT === $attribute) {
            return $director || $accountant || $user->isSuperAdmin();
        }
        if ($user->isAdmin()) {
            return true;
        }

        return match ($attribute) {
            self::CREATE_TYPE, self::LINK => $director || $accountant,
            self::EDIT_LINK, self::UNLINK => $director,
            self::POST => $accountant,
            self::MANAGE_FILES => $accountant || in_array(Role::Lawyer->value, $roles, true),
            default => false,
        };
    }
}
