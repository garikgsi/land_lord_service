<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226113000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adopt the tax, object tax, period and contractor schema while preserving existing records';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE unity_providers RENAME TO contractors');
        $this->addSql('ALTER TABLE unity_providers_history RENAME TO contractors_history');
        $this->addSql('ALTER INDEX idx_unity_providers_unity_id RENAME TO idx_contractors_unity_id');
        $this->addSql('ALTER TABLE contractors RENAME CONSTRAINT unity_providers_pkey TO contractors_pkey');

        $this->addSql('CREATE TABLE periods (id INT PRIMARY KEY CHECK (id IN (1, 2, 3)), name VARCHAR(30) NOT NULL UNIQUE)');
        $this->addSql("INSERT INTO periods (id, name) VALUES (1, 'Месяц'), (2, 'Квартал'), (3, 'Год')");
        $this->addSql('ALTER TABLE object_expense_types RENAME TO taxes');
        $this->addSql('ALTER TABLE taxes RENAME CONSTRAINT object_expense_types_pkey TO taxes_pkey');
        $this->addSql('ALTER TABLE taxes ADD period_id INT REFERENCES periods (id) ON DELETE RESTRICT');
        $this->addSql("UPDATE taxes SET period_id = CASE period WHEN 'month' THEN 1 WHEN 'quarter' THEN 2 WHEN 'year' THEN 3 END");
        $this->addSql('ALTER TABLE taxes ALTER COLUMN period_id SET NOT NULL, DROP COLUMN period');
        $this->addSql('CREATE INDEX idx_taxes_period ON taxes (period_id)');

        $this->addSql('ALTER TABLE object_expense_assignments RENAME TO object_taxes');
        $this->addSql('ALTER TABLE object_taxes RENAME CONSTRAINT object_expense_assignments_pkey TO object_taxes_pkey');
        $this->addSql('ALTER TABLE object_taxes RENAME CONSTRAINT uq_object_expense_assignment TO uq_object_tax');
        $this->addSql('ALTER TABLE object_taxes RENAME COLUMN type_id TO tax_id');
        $this->addSql('ALTER TABLE object_taxes RENAME COLUMN unity_provider_id TO contractor_id');
        $this->addSql('ALTER INDEX idx_object_expense_assignment_type RENAME TO idx_object_taxes_tax');
        $this->addSql('ALTER INDEX idx_object_expense_assignment_provider RENAME TO idx_object_taxes_contractor');

        $this->addSql('ALTER TABLE object_expense_accruals RENAME TO object_tax_accruals');
        $this->addSql('ALTER TABLE object_tax_accruals RENAME CONSTRAINT object_expense_accruals_pkey TO object_tax_accruals_pkey');
        $this->addSql('ALTER TABLE object_tax_accruals RENAME CONSTRAINT uq_object_expense_accruals_period TO uq_object_tax_accruals_period');
        $this->addSql('ALTER TABLE object_tax_accruals RENAME COLUMN assignment_id TO object_tax_id');
        $this->addSql('ALTER TABLE object_tax_accruals RENAME COLUMN coverage_end TO period_end');
        $this->addSql('ALTER INDEX idx_object_expense_accruals_assignment RENAME TO idx_object_tax_accruals_object_tax');
        $this->addSql('ALTER INDEX idx_object_expense_accruals_creator RENAME TO idx_object_tax_accruals_creator');

        $this->addSql('ALTER TABLE object_expense_payments RENAME TO object_tax_payments');
        $this->addSql('ALTER TABLE object_tax_payments RENAME CONSTRAINT object_expense_payments_pkey TO object_tax_payments_pkey');
        $this->addSql('ALTER TABLE object_tax_payments RENAME COLUMN accrual_id TO object_tax_accrual_id');
        $this->addSql('ALTER TABLE object_tax_payments RENAME COLUMN amount TO payment_sum');
        $this->addSql('ALTER INDEX idx_object_expense_payments_accrual RENAME TO idx_object_tax_payments_accrual');
        $this->addSql('ALTER INDEX idx_object_expense_payments_creator RENAME TO idx_object_tax_payments_creator');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The agreed tax and contractor schema supersedes the previous names.');
    }
}
