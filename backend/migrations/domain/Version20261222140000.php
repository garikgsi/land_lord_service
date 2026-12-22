<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Restore shared contract notification rules and keep type-specific rules user-configured';
    }

    public function up(Schema $schema): void
    {
        // Doctrine records the migration in the transaction that inserted the original copies.
        // PostgreSQL gives rules created or edited afterwards a different row transaction ID.
        $this->addSql(<<<'SQL'
            DELETE FROM notification_types AS rule
            USING doctrine_migration_versions AS migration, notification_types AS original
            WHERE migration.version = :seed_version
              AND rule.xmin = migration.xmin
              AND original.xmin = migration.xmin
              AND rule.contract_type_id <> 1
              AND original.id IN (1, 2)
              AND original.contract_type_id = 1
              AND (rule.event, rule.name, rule.days, rule.roles, rule.is_active)
                  = (original.event, original.name, original.days, original.roles, original.is_active)
            SQL, ['seed_version' => Version20261222130000::class]);

        $this->addSql('ALTER TABLE notification_types DROP CONSTRAINT chk_notification_types_contract_event');
        $this->addSql(<<<'SQL'
            UPDATE notification_types
            SET contract_type_id = NULL,
                event = CASE id WHEN 1 THEN 'contract.expiry' ELSE 'contract.indexation' END,
                name = CASE name
                    WHEN 'Окончание договора аренды' THEN 'Окончание договора'
                    WHEN 'Индексация договора аренды' THEN 'Индексация договора'
                    ELSE name
                END
            WHERE id IN (1, 2)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE notification_types ADD CONSTRAINT chk_notification_types_contract_event CHECK (
                (id = 1 AND contract_type_id IS NULL AND event IS NOT DISTINCT FROM 'contract.expiry')
                OR (id = 2 AND contract_type_id IS NULL AND event IS NOT DISTINCT FROM 'contract.indexation')
                OR (id IN (3, 4, 5) AND contract_type_id IS NULL AND event IS NULL)
                OR (id > 5 AND contract_type_id IS NOT NULL AND event IS NOT NULL
                    AND event IN ('contract.expiry', 'contract.signing', 'contract.indexation'))
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The shared rules cannot be restored to the previous scope without losing type-specific settings.');
    }
}
