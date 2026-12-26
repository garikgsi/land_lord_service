<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225183000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move activity and validity of property expense types to individual object assignments';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE object_expense_assignments
                ADD COLUMN is_active BOOLEAN,
                ADD COLUMN valid_from DATE,
                ADD COLUMN valid_until DATE
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE object_expense_assignments a
            SET is_active = t.is_active, valid_from = t.valid_from, valid_until = t.valid_until
            FROM object_expense_types t
            WHERE t.id = a.type_id
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE object_expense_assignments
                ALTER COLUMN is_active SET NOT NULL,
                ALTER COLUMN valid_from SET NOT NULL,
                ADD CONSTRAINT chk_object_expense_assignment_validity CHECK (valid_until >= valid_from)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE object_expense_types
                DROP COLUMN is_active,
                DROP COLUMN valid_from,
                DROP COLUMN valid_until
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Validity and activity may differ across objects that use the same type.');
    }
}
