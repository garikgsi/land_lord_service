<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store personal interface preferences by user and key';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE user_preferences (
                user_id INT NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                preference_key VARCHAR(64) NOT NULL,
                preference_value JSONB NOT NULL,
                PRIMARY KEY (user_id, preference_key)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_preferences');
    }
}
