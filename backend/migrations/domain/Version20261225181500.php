<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225181500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Support removing property expense assignments while preserving accrual history';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE object_expense_assignments ADD COLUMN is_deleted BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Rolling back would restore all removed assignments.');
    }
}
