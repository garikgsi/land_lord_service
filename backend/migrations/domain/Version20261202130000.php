<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the rental holiday term and identify the accruals allocated to it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contracts ADD holiday_until DATE');
        $this->addSql('ALTER TABLE contracts_history ADD holiday_until DATE');
        $this->addSql('ALTER TABLE contract_accruals ADD is_holiday BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Rolling back would discard the holiday terms and the origin of their accruals.');
    }
}
