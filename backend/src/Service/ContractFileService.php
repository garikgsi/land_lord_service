<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Contract;
use App\Entity\Fileable;
use App\Entity\FilePurpose;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class ContractFileService
{
    public function __construct(private FileableService $files)
    {
    }

    /** @return list<Fileable> */
    public function list(Contract $contract, bool $showDeleted = false, ?string $sort = null): array
    {
        $query = $this->files->forOwner($contract, FilePurpose::Attachment, $showDeleted);
        ListSort::apply($query, $sort, ['name' => 'LOWER(f.originalName)', 'sizeLabel' => 'f.sizeBytes']);

        return $query->addOrderBy('f.id', 'DESC')->getQuery()->getResult();
    }

    public function store(Contract $contract, UploadedFile $upload): Fileable
    {
        return $this->files->store($contract, $upload);
    }

    public function get(int $id, bool $showDeleted = false): Fileable
    {
        return $this->files->resolvePublicId(Contract::class, FilePurpose::Attachment, $id, showDeleted: $showDeleted);
    }

    public function restore(int $id): void
    {
        $this->files->restore(Contract::class, FilePurpose::Attachment, $id);
    }
}
