<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep existing receipts as wallet sources and distinguish automatic rent credits from cash';
    }

    public function up(Schema $schema): void
    {
        // ContractPaymentService derives the opening balance from existing active allocations
        // and the latest charge per period. Never duplicate receipts or rewrite their dates.
        $this->addSql(<<<'SQL'
            ALTER TABLE contract_payments
                ADD is_wallet_credit BOOLEAN NOT NULL DEFAULT FALSE,
                ALTER COLUMN created_by_id DROP NOT NULL,
                ADD CONSTRAINT chk_contract_payments_wallet_source CHECK (
                    (is_wallet_credit AND NOT is_deposit_credit AND created_by_id IS NULL)
                    OR (NOT is_wallet_credit AND created_by_id IS NOT NULL)
                )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Wallet credits must remain distinguishable from cash receipts.');
    }
}
