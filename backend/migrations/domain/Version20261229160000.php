<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow automatic accrual recalculations without assigning a human author';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contract_accruals_correction ALTER COLUMN created_by_id DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT EXISTS (SELECT 1 FROM contract_accruals_correction WHERE created_by_id IS NULL)'), 'Automatic corrections have no human author.');
        $this->addSql('ALTER TABLE contract_accruals_correction ALTER COLUMN created_by_id SET NOT NULL');
    }
}
