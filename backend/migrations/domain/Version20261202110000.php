<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Link rental payments to accrual periods and retain cancelled payments';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL is required.');

        $this->addSql('ALTER TABLE contract_payments ADD is_deleted BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE contract_payment_allocations (
                contract_payment_id INT NOT NULL REFERENCES contract_payments (id) ON DELETE RESTRICT,
                contract_accrual_id INT NOT NULL REFERENCES contract_accruals (id) ON DELETE RESTRICT,
                amount NUMERIC NOT NULL CHECK (amount > 0),
                PRIMARY KEY (contract_payment_id, contract_accrual_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_contract_payment_allocations_accrual ON contract_payment_allocations (contract_accrual_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Rolling back would lose payment allocations and the cancellation state.');
    }
}
