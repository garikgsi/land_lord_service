<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep deleted rental contract and EGRN attachments for restoration';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contract_files ADD is_deleted BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql('ALTER TABLE object_egrn_files ADD is_deleted BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE object_egrn_files DROP is_deleted');
        $this->addSql('ALTER TABLE contract_files DROP is_deleted');
    }
}
