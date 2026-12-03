<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow a renewal indexation percentage without a scheduled date';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE contracts
                DROP CONSTRAINT chk_contracts_increase_pair,
                ADD CONSTRAINT chk_contracts_increase_pair CHECK (
                    (increase_date IS NULL) = (increase_percent IS NULL)
                    OR (indexation_on_renewal AND increase_date IS NULL)
                )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Contracts with a renewal percentage may have no indexation date.');
    }
}
