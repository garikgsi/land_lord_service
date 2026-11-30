<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow open-ended utility provider contracts and archived versions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE unity_provider_contracts ALTER COLUMN expiry_date DROP NOT NULL');
        $this->addSql('ALTER TABLE unity_provider_contracts_history ALTER COLUMN expiry_date DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE unity_provider_contracts_history ALTER COLUMN expiry_date SET NOT NULL');
        $this->addSql('ALTER TABLE unity_provider_contracts ALTER COLUMN expiry_date SET NOT NULL');
    }
}
