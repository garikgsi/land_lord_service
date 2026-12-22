<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow a contract utility payment method that does not generate accruals';
    }

    public function up(Schema $schema): void
    {
        foreach (['contracts', 'contracts_history'] as $table) {
            $this->addSql("ALTER TABLE $table DROP CONSTRAINT chk_{$table}_utility_payment, ADD CONSTRAINT chk_{$table}_utility_payment CHECK (utility_payment IN ('agent', 'variable', 'independent', 'not_accrued'))");
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM contracts WHERE utility_payment = 'not_accrued' UNION ALL SELECT 1 FROM contracts_history WHERE utility_payment = 'not_accrued')"), 'Remove the dependency on the not_accrued payment method before rolling back.');
        foreach (['contracts', 'contracts_history'] as $table) {
            $this->addSql("ALTER TABLE $table DROP CONSTRAINT chk_{$table}_utility_payment, ADD CONSTRAINT chk_{$table}_utility_payment CHECK (utility_payment IN ('agent', 'variable', 'independent'))");
        }
    }
}
