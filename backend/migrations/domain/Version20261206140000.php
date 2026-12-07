<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move contract documents, EGRN documents and avatars into fileables, preserving public links';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('LOCK TABLE contract_files, object_egrn_files, users IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            ALTER TABLE fileables
                ALTER COLUMN storage_name TYPE VARCHAR(255),
                ALTER COLUMN size_bytes DROP NOT NULL,
                DROP CONSTRAINT uniq_fileables_storage_name,
                ADD purpose VARCHAR(24) NOT NULL DEFAULT 'attachment',
                ADD storage_location VARCHAR(24) NOT NULL DEFAULT 'fileable',
                ADD legacy_id INT,
                ADD document_date DATE,
                ADD uploaded_by_id INT REFERENCES users (id) ON DELETE RESTRICT,
                ADD CONSTRAINT uniq_fileables_storage_key UNIQUE (storage_location, storage_name),
                ADD CONSTRAINT uniq_fileables_legacy_id UNIQUE (entity_type, purpose, legacy_id)
            SQL);
        $this->addSql('CREATE INDEX idx_fileables_uploaded_by ON fileables (uploaded_by_id)');
        // Keep generated IDs above every existing public ID in both registries.
        $this->addSql(<<<'SQL'
            SELECT setval(pg_get_serial_sequence('fileables', 'id'), GREATEST(
                (SELECT last_value FROM fileables_id_seq),
                (SELECT COALESCE(MAX(id), 0) FROM fileables),
                (SELECT COALESCE(MAX(id), 0) FROM contract_files),
                (SELECT COALESCE(MAX(id), 0) FROM object_egrn_files)
            ), true)
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO fileables (
                entity_type, entity_id, purpose, storage_location, legacy_id,
                original_name, storage_name, mime_type, size_bytes, created_at, is_deleted
            )
            SELECT 'contracts', contract_id::text, 'attachment', 'contract', id,
                   original_name, storage_name, mime_type, size_bytes, created_at, is_deleted
            FROM contract_files ORDER BY id
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO fileables (
                entity_type, entity_id, purpose, storage_location, legacy_id, document_date,
                uploaded_by_id, original_name, storage_name, mime_type, created_at, is_deleted
            )
            SELECT 'objects', object_id::text, 'egrn', 'egrn', id, document_date,
                   author_id, name, storage_name, 'application/octet-stream', document_date::timestamp, is_deleted
            FROM object_egrn_files ORDER BY id
            SQL);
        $this->addSql('ALTER TABLE users ADD avatar_file_id INT REFERENCES fileables (id) ON DELETE SET NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_users_avatar_file ON users (avatar_file_id)');
        $this->addSql(<<<'SQL'
            WITH avatars AS (
                INSERT INTO fileables (entity_type, entity_id, purpose, storage_location, original_name, storage_name, mime_type)
                SELECT 'users', id::text, 'avatar', 'avatar', avatar, avatar, CASE
                    WHEN lower(avatar) LIKE '%.jpg' OR lower(avatar) LIKE '%.jpeg' THEN 'image/jpeg'
                    WHEN lower(avatar) LIKE '%.png' THEN 'image/png'
                    WHEN lower(avatar) LIKE '%.webp' THEN 'image/webp'
                    ELSE 'application/octet-stream'
                END
                FROM users WHERE avatar IS NOT NULL
                RETURNING id, entity_id
            )
            UPDATE users SET avatar_file_id = avatars.id FROM avatars WHERE users.id = avatars.entity_id::int
            SQL);
        $this->addSql('ALTER TABLE users DROP COLUMN avatar');
        $this->addSql('DROP TABLE contract_files, object_egrn_files');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restoring the former stores would require moving new polymorphic attachments and their contents.');
    }
}
