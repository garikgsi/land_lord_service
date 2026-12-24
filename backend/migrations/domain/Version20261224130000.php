<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Refresh unpaid rent deadlines in current and future periods for contracts with amended payment terms';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            WITH open_rent AS (
                SELECT a.id, a.period_month, contract.payment_order, contract.payment_due_day,
                       contract.payment_period, contract.contract_date,
                       LEAST(contract.expiry_date, contract.annulment_date) AS lease_end,
                       (a.period_month + make_interval(months => a.billing_months))::date AS next_period,
                       GREATEST(contract.contract_date,
                           (LEAST(contract.valid_from, signed_history.valid_from) AT TIME ZONE 'UTC' AT TIME ZONE 'Europe/Moscow')::date
                       ) AS first_available_day
                FROM contract_accruals a
                JOIN contracts contract ON contract.id = a.contract_id
                LEFT JOIN LATERAL (
                    SELECT MIN(valid_from) AS valid_from FROM contracts_history
                    WHERE id = contract.id AND is_signed
                ) signed_history ON true
                LEFT JOIN LATERAL (
                    SELECT amount FROM contract_accruals_correction
                    WHERE contract_accrual_id = a.id ORDER BY created_at DESC, id DESC LIMIT 1
                ) correction ON true
                LEFT JOIN LATERAL (
                    SELECT SUM(allocation.amount) AS amount
                    FROM contract_payment_allocations allocation
                    JOIN contract_payments payment ON payment.id = allocation.contract_payment_id
                    WHERE allocation.contract_accrual_id = a.id AND NOT payment.is_deleted
                ) paid ON true
                WHERE contract.is_signed AND NOT contract.is_deleted AND NOT a.is_security_deposit AND a.utility_status IS NULL
                    AND a.period_month >= date_trunc(contract.payment_period, CURRENT_TIMESTAMP AT TIME ZONE 'Europe/Moscow')::date
                    AND COALESCE(correction.amount, a.amount) > COALESCE(paid.amount, 0)
                    AND EXISTS (
                        SELECT 1 FROM contracts_history archived WHERE archived.id = contract.id
                        AND (archived.payment_order, archived.payment_due_day) IS DISTINCT FROM (contract.payment_order, contract.payment_due_day)
                    )
            ), due_months AS (
                SELECT open_rent.*, CASE payment_order WHEN 'advance' THEN period_month ELSE next_period END AS due_month
                FROM open_rent
            ), scheduled_dates AS (
                SELECT due_months.*, LEAST(due_month + COALESCE(payment_due_day - 1, 31),
                           (due_month + INTERVAL '1 month - 1 day')::date) AS scheduled_date
                FROM due_months
            ), deadlines AS (
                SELECT id, CASE
                    WHEN payment_order = 'credit' AND lease_end >= period_month AND lease_end < next_period - 1 THEN lease_end + 5
                    WHEN payment_order = 'advance' AND date_trunc(payment_period, contract_date::timestamp)::date = period_month
                        AND first_available_day > scheduled_date THEN first_available_day + 5
                    ELSE scheduled_date END AS due_date
                FROM scheduled_dates
            )
            UPDATE contract_accruals a
            SET payment_due_date = deadlines.due_date
            FROM deadlines
            WHERE a.id = deadlines.id AND a.payment_due_date IS DISTINCT FROM deadlines.due_date
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The old deadlines cannot be inferred after applying subsequent changes.');
    }
}
