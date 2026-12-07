<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the first completion of assigned personal calendar events';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE personal_calendar_completions (
                event_id INT PRIMARY KEY REFERENCES personal_calendar_events (id) ON DELETE RESTRICT,
                user_id INT NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
                completed_at TIMESTAMP(6) WITH TIME ZONE NOT NULL
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE personal_calendar_completions');
    }
}
