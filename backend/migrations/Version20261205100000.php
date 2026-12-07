<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add descriptions, colors and creator visibility to personal calendar events';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE personal_calendar_events
                ADD COLUMN description TEXT NOT NULL DEFAULT '',
                ADD COLUMN color VARCHAR(7) CHECK (color ~ '^#[0-9a-f]{6}$'),
                ADD COLUMN created_by_id INT REFERENCES users (id) ON DELETE SET NULL
            SQL);
        $this->addSql('CREATE INDEX idx_personal_calendar_events_creator_date ON personal_calendar_events (created_by_id, event_date, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_personal_calendar_events_creator_date');
        $this->addSql('ALTER TABLE personal_calendar_events DROP COLUMN created_by_id, DROP COLUMN color, DROP COLUMN description');
    }
}
