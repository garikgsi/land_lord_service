<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep deleted accruals for history and enforce uniqueness only for active charges';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contract_accruals ADD deleted_at TIMESTAMP(6) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE contract_accruals_correction ALTER COLUMN created_at TYPE TIMESTAMP(6) WITHOUT TIME ZONE');
        $this->addSql('DROP INDEX uq_contract_accruals_month, uq_contract_accruals_long_period, uq_contract_utility_accruals_month, uq_contract_accruals_security_deposit');
        $this->addSql('CREATE UNIQUE INDEX uq_contract_accruals_month ON contract_accruals (contract_id, period_month, is_security_deposit) WHERE utility_status IS NULL AND billing_months = 1 AND deleted_at IS NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_contract_accruals_long_period ON contract_accruals (contract_id, period_month, is_holiday) WHERE utility_status IS NULL AND billing_months > 1 AND deleted_at IS NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_contract_utility_accruals_month ON contract_accruals (contract_id, period_month) WHERE utility_status IS NOT NULL AND deleted_at IS NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_contract_accruals_security_deposit ON contract_accruals (contract_id) WHERE is_security_deposit AND deleted_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Deleted and reissued accruals may share the same contract and period.');
    }
}
