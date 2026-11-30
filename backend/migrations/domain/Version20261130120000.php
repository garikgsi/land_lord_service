<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the indexation-on-renewal flag on rental contracts and their archived versions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contracts ADD indexation_on_renewal BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql('ALTER TABLE contracts_history ADD indexation_on_renewal BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contracts_history DROP indexation_on_renewal');
        $this->addSql('ALTER TABLE contracts DROP indexation_on_renewal');
    }
}
