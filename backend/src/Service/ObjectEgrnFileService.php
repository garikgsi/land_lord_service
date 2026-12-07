<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Fileable;
use App\Entity\FilePurpose;
use App\Entity\RentalObject;
use App\Entity\User;
use App\Exception\InputException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class ObjectEgrnFileService
{
    public function __construct(private FileableService $files)
    {
    }

    /** @return list<Fileable> */
    public function list(RentalObject $object, bool $showDeleted = false, ?string $sort = null): array
    {
        $query = $this->files->forOwner($object, FilePurpose::Egrn, $showDeleted);
        ListSort::apply($query, $sort, ['name' => 'LOWER(f.originalName)', 'date' => 'f.documentDate']);

        return $query->addOrderBy('f.documentDate', 'DESC')->addOrderBy('f.id', 'DESC')->getQuery()->getResult();
    }

    public function store(RentalObject $object, User $author, string $inputDate, ?UploadedFile $upload): Fileable
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $inputDate) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $inputDate) : false;
        if (!$date || $date->format('Y-m-d') !== $inputDate || '0000' === $date->format('Y')) {
            throw new InputException('date', 'Укажите корректную дату.');
        }
        if (!$upload?->isValid() || $upload->getSize() > FileableService::MAX_FILE_BYTES) {
            throw new InputException('file', 'Выберите файл размером до 20 МБ.');
        }

        return $this->files->store($object, $upload, FilePurpose::Egrn, $date, $author);
    }

    public function get(int $objectId, int $id, bool $showDeleted = false): Fileable
    {
        return $this->files->resolvePublicId(RentalObject::class, FilePurpose::Egrn, $id, $objectId, $showDeleted);
    }

    public function restore(int $objectId, int $id): void
    {
        $this->files->restore(RentalObject::class, FilePurpose::Egrn, $id, $objectId);
    }
}
