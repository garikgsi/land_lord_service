<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track a single security deposit charge per contract and transfers from its balance';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contract_accruals ADD is_security_deposit BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql('ALTER TABLE contract_accruals DROP CONSTRAINT uq_contract_accruals_month');
        $this->addSql('ALTER TABLE contract_accruals ADD CONSTRAINT uq_contract_accruals_month UNIQUE (contract_id, period_month, is_security_deposit)');
        $this->addSql('CREATE UNIQUE INDEX uq_contract_accruals_security_deposit ON contract_accruals (contract_id) WHERE is_security_deposit');
        $this->addSql('ALTER TABLE contract_accruals ALTER COLUMN created_at TYPE TIMESTAMP(6) WITHOUT TIME ZONE');
        $this->addSql('ALTER TABLE contract_payments ALTER COLUMN created_at TYPE TIMESTAMP(6) WITHOUT TIME ZONE');
        $this->addSql('ALTER TABLE contract_payments ADD is_deposit_credit BOOLEAN NOT NULL DEFAULT FALSE, ADD cancelled_at TIMESTAMP(6) WITHOUT TIME ZONE');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Rolling back would discard security deposit charges, transfers and cancellation dates.');
    }
}
