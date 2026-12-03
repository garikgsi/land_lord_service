<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\User;
use App\Security\Role;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SuperAdminAccessTest extends KernelTestCase
{
    public function testSystemAccountInheritsEveryApplicationRole(): void
    {
        $security = self::getContainer()->get('security.authorization_checker');
        $superAdmin = new User('super-admin-access@example.test');
        $superAdmin->setActive(true);
        $superAdmin->setRoles([Role::SuperAdmin->value]);

        foreach (Role::cases() as $role) {
            self::assertTrue($security->isGrantedForUser($superAdmin, $role->value), $role->value);
        }
        self::assertSame([Role::SuperAdmin->value, Role::Admin->value], $superAdmin->getAssignedRoles());

        $admin = new User('admin-access@example.test');
        $admin->setActive(true);
        $admin->setRoles([Role::Admin->value]);
        self::assertFalse($security->isGrantedForUser($admin, Role::SuperAdmin->value));
    }

    public function testSuperAdministratorPassesEveryBusinessVoter(): void
    {
        $security = self::getContainer()->get('security.authorization_checker');
        $user = new User('super-admin-voters@example.test');
        $user->setActive(true);
        $user->setRoles([Role::SuperAdmin->value]);

        foreach ([
            'RENTAL_REGISTRY_EDIT',
            'METER_EDIT',
            'METER_INSTALL',
            'METER_READING_EDIT',
            'NOTIFICATION_SETTINGS_EDIT',
            'LEGAL_DASHBOARD_VIEW',
        ] as $permission) {
            self::assertTrue($security->isGrantedForUser($user, $permission), $permission);
        }
    }
}
