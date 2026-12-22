<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make area optional by rental contract type while preserving existing space records';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contract_types ADD uses_area BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql('ALTER TABLE contract_types_history ADD uses_area BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql('UPDATE contract_types SET uses_area = TRUE WHERE id = 1');
        $this->addSql('ALTER TABLE spaces DROP CONSTRAINT spaces_square_check, ADD CONSTRAINT spaces_square_check CHECK (square >= 0)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT EXISTS (SELECT 1 FROM spaces WHERE square = 0)'), 'Remove the dependency on zero-area spaces before rolling back.');
        $this->addSql('ALTER TABLE spaces DROP CONSTRAINT spaces_square_check, ADD CONSTRAINT spaces_square_check CHECK (square > 0)');
        $this->addSql('ALTER TABLE contract_types_history DROP uses_area');
        $this->addSql('ALTER TABLE contract_types DROP uses_area');
    }
}
