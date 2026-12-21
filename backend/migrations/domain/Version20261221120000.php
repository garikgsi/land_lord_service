<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Link multiple meters to supplier contracts and consolidate matching contracts within each object';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE unity_provider_contracts ADD meter_ids JSONB DEFAULT NULL, ADD merged_into_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE unity_provider_contracts_history ADD meter_ids JSONB DEFAULT NULL, ADD merged_into_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE unity_provider_contracts ADD CONSTRAINT fk_provider_contract_merged_into FOREIGN KEY (merged_into_id) REFERENCES unity_provider_contracts(id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX idx_provider_contract_merged_into ON unity_provider_contracts (merged_into_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE unity_provider_contract_meters (
                contract_id INT NOT NULL REFERENCES unity_provider_contracts(id) ON DELETE RESTRICT,
                meter_id INT NOT NULL REFERENCES meters(id) ON DELETE RESTRICT,
                PRIMARY KEY (contract_id, meter_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_provider_contract_meters_meter ON unity_provider_contract_meters (meter_id)');

        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE provider_contract_merges ON COMMIT DROP AS
            WITH communications AS (
                SELECT contract_id, array_agg(unity_id ORDER BY unity_id) AS ids
                FROM unity_provider_contract_unities
                GROUP BY contract_id
            ), matches AS (
                SELECT c.id, MIN(c.id) OVER (
                    PARTITION BY c.object_id, c.unity_provider_id, u.ids, c.contract_num, c.expiry_date
                ) AS keeper_id
                FROM unity_provider_contracts c
                JOIN communications u ON u.contract_id = c.id
                WHERE NOT c.is_deleted
            )
            SELECT id, keeper_id FROM matches WHERE id <> keeper_id
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO unity_provider_contract_meters (contract_id, meter_id)
            SELECT DISTINCT COALESCE(duplicate.keeper_id, c.id), c.meter_id
            FROM unity_provider_contracts c
            LEFT JOIN provider_contract_merges duplicate ON duplicate.id = c.id
            WHERE c.meter_id IS NOT NULL
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE unity_provider_contracts c
            SET is_deleted = TRUE,
                merged_into_id = duplicate.keeper_id,
                meter_ids = CASE WHEN c.meter_id IS NOT NULL THEN jsonb_build_array(c.meter_id) END
            FROM provider_contract_merges duplicate
            WHERE c.id = duplicate.id
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE unity_provider_contracts c
            SET meter_ids = m.ids, meter_id = m.first_meter
            FROM (
                SELECT contract_id, jsonb_agg(meter_id ORDER BY meter_id) AS ids, MIN(meter_id) AS first_meter
                FROM unity_provider_contract_meters
                GROUP BY contract_id
            ) m
            WHERE c.id = m.contract_id
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE unity_provider_contracts_history
            SET meter_ids = jsonb_build_array(meter_id)
            WHERE meter_id IS NOT NULL AND meter_ids IS NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Rolling back would lose the consolidated meter associations.');
    }
}
