<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225182000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Use the shared supplier directory for property payment recipients';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM unity_providers p
                WHERE NOT p.is_deleted
                  AND EXISTS (
                      SELECT 1 FROM object_expense_assignments a WHERE btrim(a.counterparty) = btrim(p.name)
                  )
                GROUP BY btrim(p.name)
                HAVING COUNT(*) > 1
            )
            SQL), 'Several active suppliers share a property recipient name. Resolve the duplicate suppliers before migration.');

        $this->addSql('ALTER TABLE object_expense_assignments ADD COLUMN unity_provider_id INT');
        $this->addSql(<<<'SQL'
            INSERT INTO unity_providers (name)
            SELECT DISTINCT btrim(a.counterparty)
            FROM object_expense_assignments a
            WHERE NOT EXISTS (
                SELECT 1 FROM unity_providers p WHERE NOT p.is_deleted AND btrim(p.name) = btrim(a.counterparty)
            )
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE object_expense_assignments a
            SET unity_provider_id = (
                SELECT p.id FROM unity_providers p WHERE NOT p.is_deleted AND btrim(p.name) = btrim(a.counterparty)
            )
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE object_expense_assignments
                ALTER COLUMN unity_provider_id SET NOT NULL,
                ADD FOREIGN KEY (unity_provider_id) REFERENCES unity_providers (id) ON DELETE RESTRICT,
                DROP COLUMN counterparty
            SQL);
        $this->addSql('CREATE INDEX idx_object_expense_assignment_provider ON object_expense_assignments (unity_provider_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Rolling back would discard supplier identities on property expense assignments.');
    }
}
