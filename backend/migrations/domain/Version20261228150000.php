<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record creation time for new personal calendar events';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personal_calendar_events ADD COLUMN created_at TIMESTAMP(6) WITH TIME ZONE');
        $this->addSql('ALTER TABLE personal_calendar_events ALTER COLUMN created_at SET DEFAULT clock_timestamp()');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personal_calendar_events DROP COLUMN created_at');
    }
}
