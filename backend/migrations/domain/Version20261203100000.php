<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow holiday accruals on drafts and charge existing signed contracts on the security deposit cutover date';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER contract_accruals_require_signed ON contract_accruals');
        $this->addSql('DROP FUNCTION require_signed_accrual_contract()');
        $this->addSql(<<<'SQL'
            WITH cutover AS (
                SELECT (statement_timestamp() AT TIME ZONE 'Europe/Moscow')::date AS charge_date,
                       statement_timestamp() AT TIME ZONE 'UTC' AS created_at
            ), charges AS (
                INSERT INTO contract_accruals (
                    contract_id, period_month, period_start, period_end, monthly_payment,
                    amount, is_security_deposit, created_at
                )
                SELECT contract.id, date_trunc('month', cutover.charge_date::timestamp)::date,
                       cutover.charge_date, cutover.charge_date, contract.security_payment,
                       contract.security_payment, TRUE, cutover.created_at
                FROM contracts contract CROSS JOIN cutover
                WHERE contract.is_signed AND NOT contract.is_deleted AND contract.security_payment > 0
                  AND NOT EXISTS (
                      SELECT 1 FROM contract_accruals accrual
                      WHERE accrual.contract_id = contract.id AND accrual.is_security_deposit
                  )
                ON CONFLICT DO NOTHING
                RETURNING contract_id, amount, created_at
            )
            INSERT INTO contract_history_events (contract_id, action, amount, occurred_at)
            SELECT contract_id, 'deposit_charged', amount, created_at
            FROM charges
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Security deposit charges may already have receipts and drafts may already have holiday accruals.');
    }
}
