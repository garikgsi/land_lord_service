<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fileables')]
#[ORM\Index(name: 'idx_fileables_entity', columns: ['entity_type', 'entity_id', 'is_deleted', 'id'])]
#[ORM\UniqueConstraint(name: 'uniq_fileables_storage_key', columns: ['storage_location', 'storage_name'])]
#[ORM\UniqueConstraint(name: 'uniq_fileables_legacy_id', columns: ['entity_type', 'purpose', 'legacy_id'])]
#[ORM\Index(name: 'idx_fileables_uploaded_by', columns: ['uploaded_by_id'])]
class Fileable
{
    use HasDeletion;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    public readonly \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\Column(name: 'entity_type', length: 80)]
        public readonly string $entityType,
        #[ORM\Column(name: 'entity_id', length: 255)]
        public readonly string $entityId,
        #[ORM\Column(name: 'original_name', type: Types::TEXT)]
        public private(set) string $originalName,
        #[ORM\Column(name: 'storage_name', length: 255)]
        public readonly string $storageName,
        #[ORM\Column(name: 'mime_type', length: 255)]
        public readonly string $mimeType,
        #[ORM\Column(name: 'size_bytes', nullable: true)]
        public readonly ?int $sizeBytes,
        #[ORM\Column(length: 24, enumType: FilePurpose::class, options: ['default' => 'attachment'])]
        public readonly FilePurpose $purpose = FilePurpose::Attachment,
        #[ORM\Column(name: 'document_date', type: Types::DATE_IMMUTABLE, nullable: true)]
        public readonly ?\DateTimeImmutable $documentDate = null,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'uploaded_by_id', onDelete: 'RESTRICT')]
        public readonly ?User $uploadedBy = null,
        #[ORM\Column(name: 'storage_location', length: 24, enumType: FileStorageLocation::class, options: ['default' => 'fileable'])]
        public readonly FileStorageLocation $storageLocation = FileStorageLocation::Fileable,
        #[ORM\Column(name: 'legacy_id', nullable: true)]
        private readonly ?int $legacyId = null,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function rename(string $name): void
    {
        $this->originalName = $name;
    }

    public function getPublicId(): ?int
    {
        return $this->legacyId ?? $this->id;
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
