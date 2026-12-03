<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store contract utility payment methods and non-monetary utility accruals';
    }

    public function up(Schema $schema): void
    {
        foreach (['contracts', 'contracts_history'] as $table) {
            $this->addSql("ALTER TABLE $table ADD utility_payment VARCHAR(16) NOT NULL DEFAULT 'variable'");
            $this->addSql("ALTER TABLE $table ADD CONSTRAINT chk_{$table}_utility_payment CHECK (utility_payment IN ('agent', 'variable', 'independent'))");
        }
        $this->addSql(<<<'SQL'
            ALTER TABLE contract_accruals
                ADD utility_status VARCHAR(16),
                ALTER COLUMN amount DROP NOT NULL,
                ALTER COLUMN monthly_payment DROP NOT NULL,
                DROP CONSTRAINT uq_contract_accruals_month,
                ADD CONSTRAINT chk_contract_accruals_utility CHECK (
                    (utility_status IS NULL AND amount IS NOT NULL AND monthly_payment IS NOT NULL)
                    OR
                    (utility_status IN ('unpaid', 'partial', 'paid', 'cancelled')
                     AND utility_status IS NOT NULL AND NOT is_security_deposit
                     AND amount IS NULL AND monthly_payment IS NULL)
                )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uq_contract_accruals_month ON contract_accruals (contract_id, period_month, is_security_deposit) WHERE utility_status IS NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_contract_utility_accruals_month ON contract_accruals (contract_id, period_month) WHERE utility_status IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Rolling back would discard utility accruals, their statuses and utility payment methods.');
    }
}
