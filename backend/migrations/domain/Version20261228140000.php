<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain official day transfers in the imported production calendar';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE production_calendar_years ADD delivery_overrides JSONB CHECK (jsonb_typeof(delivery_overrides) = 'object')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE production_calendar_years DROP delivery_overrides');
    }
}
