<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Apply unspent contract wallet balances to existing rent accruals, oldest period first';
    }

    public function up(Schema $schema): void
    {
        // Lock before reading the balance, in the same order as normal contract operations.
        $this->addSql(<<<'SQL'
            DO $wallet$
            DECLARE
                contract_key int;
                target record;
                available numeric;
                credit numeric;
                payment_key int;
                stamp timestamptz;
            BEGIN
                FOR contract_key IN
                    SELECT c.id FROM contracts c
                    WHERE NOT c.is_deleted AND EXISTS (
                        SELECT 1 FROM contract_payments p
                        WHERE p.contract_id = c.id AND NOT p.is_deleted
                          AND NOT p.is_deposit_credit AND NOT p.is_wallet_credit
                    )
                    ORDER BY c.id FOR UPDATE OF c
                LOOP
                    available := NULL;
                    stamp := clock_timestamp();
                    FOR target IN
                        WITH periods AS (
                            SELECT a.id, a.period_month, COALESCE(c.amount, a.amount) AS charged,
                                   COALESCE(SUM(l.amount) FILTER (WHERE p.id IS NOT NULL), 0) AS paid,
                                   COALESCE(SUM(l.amount) FILTER (WHERE NOT p.is_deposit_credit), 0) AS non_deposit,
                                   COALESCE(SUM(l.amount) FILTER (WHERE p.is_wallet_credit), 0) AS transferred
                            FROM contract_accruals a
                            LEFT JOIN LATERAL (
                                SELECT amount FROM contract_accruals_correction
                                WHERE contract_accrual_id = a.id ORDER BY created_at DESC, id DESC LIMIT 1
                            ) c ON true
                            LEFT JOIN contract_payment_allocations l ON l.contract_accrual_id = a.id
                            LEFT JOIN contract_payments p ON p.id = l.contract_payment_id
                                AND p.contract_id = a.contract_id AND NOT p.is_deleted
                            WHERE a.contract_id = contract_key AND a.deleted_at IS NULL
                              AND NOT a.is_security_deposit AND a.utility_status IS NULL
                            GROUP BY a.id, c.amount
                        ), balances AS (
                            SELECT id, period_month, charged - paid AS remaining,
                                   SUM(LEAST(non_deposit, GREATEST(paid - charged, 0)) - transferred) OVER () AS wallet
                            FROM periods
                        )
                        SELECT * FROM balances WHERE remaining > 0 AND wallet > 0 ORDER BY period_month, id
                    LOOP
                        available := COALESCE(available, target.wallet);
                        credit := LEAST(available, target.remaining);
                        INSERT INTO contract_payments (contract_id, payment_date, amount, created_at, is_wallet_credit)
                        VALUES (contract_key, (stamp AT TIME ZONE 'Europe/Moscow')::date, credit, stamp AT TIME ZONE 'UTC', TRUE)
                        RETURNING id INTO payment_key;

                        INSERT INTO contract_payment_allocations (contract_payment_id, contract_accrual_id, amount)
                        VALUES (payment_key, target.id, credit);

                        INSERT INTO contract_history_events (contract_id, action, period_month, amount, payment_date, occurred_at)
                        VALUES (contract_key, 'wallet_credited', target.period_month, credit,
                                (stamp AT TIME ZONE 'Europe/Moscow')::date, stamp AT TIME ZONE 'UTC');

                        available := available - credit;
                        EXIT WHEN available = 0;
                    END LOOP;
                END LOOP;
            END;
            $wallet$
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Historical wallet credits cannot be distinguished from subsequent automatic credits.');
    }
}
