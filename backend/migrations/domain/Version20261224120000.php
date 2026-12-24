<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store contract payment terms and freeze the due date of each rental charge';
    }

    public function up(Schema $schema): void
    {
        foreach (['contracts', 'contracts_history'] as $table) {
            $this->addSql("ALTER TABLE $table ADD payment_order VARCHAR(7) NOT NULL DEFAULT 'advance' CHECK (payment_order IN ('advance', 'credit')), ADD payment_period VARCHAR(7) NOT NULL DEFAULT 'month' CHECK (payment_period IN ('month', 'quarter', 'year')), ADD payment_due_day INT DEFAULT 5 CHECK (payment_due_day BETWEEN 1 AND 31)");
        }
        $this->addSql('ALTER TABLE contract_accruals ADD payment_due_date DATE DEFAULT NULL, ADD billing_months SMALLINT NOT NULL DEFAULT 1 CHECK (billing_months IN (1, 3, 12))');
        $this->addSql('DROP INDEX uq_contract_accruals_month');
        $this->addSql('CREATE UNIQUE INDEX uq_contract_accruals_month ON contract_accruals (contract_id, period_month, is_security_deposit) WHERE (utility_status IS NULL AND billing_months = 1)');
        $this->addSql('CREATE UNIQUE INDEX uq_contract_accruals_long_period ON contract_accruals (contract_id, period_month, is_holiday) WHERE (utility_status IS NULL AND billing_months > 1)');
        $this->addSql(<<<'SQL'
            UPDATE contract_accruals accrual
            SET payment_due_date = CASE
                WHEN accrual.is_security_deposit THEN accrual.period_start
                WHEN accrual.period_month = date_trunc('month', contract.contract_date)::date
                     AND contract.contract_date > accrual.period_month + 4 THEN contract.contract_date + 5
                ELSE accrual.period_month + 4
            END
            FROM contracts contract
            WHERE contract.id = accrual.contract_id AND accrual.utility_status IS NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Rolling back would discard payment terms and due dates.');
    }
}
