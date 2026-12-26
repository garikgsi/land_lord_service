<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep cancelled property tax payments out of balances without removing their records';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE object_tax_payments ADD is_deleted BOOLEAN DEFAULT FALSE NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT EXISTS (SELECT 1 FROM object_tax_payments WHERE is_deleted)'), 'Rollback would restore cancelled property tax payments.');
        $this->addSql('ALTER TABLE object_tax_payments DROP is_deleted');
    }
}
