<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist service-wide meter reading settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE service_settings (id SMALLINT PRIMARY KEY CHECK (id = 1), meter_readings_enabled BOOLEAN NOT NULL)');
        $this->addSql('INSERT INTO service_settings (id, meter_readings_enabled) VALUES (1, TRUE)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE service_settings');
    }
}
