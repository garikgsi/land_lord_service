<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store notification channel schedules and the Russian production calendar';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE notification_channel_schedules (
                channel VARCHAR(10) PRIMARY KEY,
                schedule JSONB NOT NULL CHECK (jsonb_typeof(schedule) = 'object')
            )
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO notification_channel_schedules (channel, schedule) VALUES
                ('push', '{"start":"10:00","end":"18:00","enabled":true}'),
                ('email', '{"start":"10:00","end":"18:00","enabled":true}')
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE user_notification_channel_schedules (
                user_id INT NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                channel VARCHAR(10) NOT NULL,
                schedule JSONB NOT NULL CHECK (jsonb_typeof(schedule) = 'object'),
                PRIMARY KEY (user_id, channel)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE production_calendar_years (
                year SMALLINT PRIMARY KEY,
                days_off JSONB NOT NULL CHECK (jsonb_typeof(days_off) = 'array')
            )
            SQL);
        $this->addSql('ALTER TABLE notification_deliveries DROP CONSTRAINT notification_deliveries_channel_check');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE notification_deliveries ADD CONSTRAINT notification_deliveries_channel_check CHECK (channel IN ('db', 'email', 'push'))");
        $this->addSql('DROP TABLE production_calendar_years');
        $this->addSql('DROP TABLE user_notification_channel_schedules');
        $this->addSql('DROP TABLE notification_channel_schedules');
    }
}
