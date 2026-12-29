<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Fileable;
use App\Entity\ObjectTax;
use App\Entity\RentalObject;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ObjectTaxFileService
{
    public function __construct(
        private ObjectTaxService $assignments,
        private FileableService $files,
        private EntityManagerInterface $em,
    ) {
    }

    /** @return list<Fileable> */
    public function list(RentalObject $object, int $objectTaxId): array
    {
        return $this->files->list($this->assignment($object, $objectTaxId));
    }

    public function store(RentalObject $object, int $objectTaxId, User $author, ?UploadedFile $upload, ?string $downloadName = null): Fileable
    {
        $assignment = $this->assignment($object, $objectTaxId);
        $stored = null;

        try {
            return $this->em->wrapInTransaction(function () use ($assignment, $author, $upload, $downloadName, &$stored): Fileable {
                SoftDeletionGuard::assertActive($this->em, $assignment->object, $assignment);
                $stored = $this->files->store($assignment, $upload, uploadedBy: $author, downloadName: $downloadName);

                return $stored;
            });
        } catch (\Throwable $exception) {
            if (null !== $stored) {
                $this->files->removeContents($stored);
            }

            throw $exception;
        }
    }

    public function rename(RentalObject $object, int $objectTaxId, int $id, string $name): Fileable
    {
        $assignment = $this->assignment($object, $objectTaxId);

        return $this->em->wrapInTransaction(function () use ($assignment, $id, $name): Fileable {
            SoftDeletionGuard::assertActive($this->em, $assignment->object, $assignment);
            return $this->files->rename($assignment, $id, $name);
        });
    }

    public function getForDownload(RentalObject $object, int $objectTaxId, int $id): Fileable
    {
        return $this->files->getForDownload($this->assignment($object, $objectTaxId), $id);
    }

    private function assignment(RentalObject $object, int $id): ObjectTax
    {
        $assignment = $this->assignments->get($object, $id);
        if ($assignment->isDeleted()) {
            throw new NotFoundHttpException('Тип начисления не привязан к этому объекту.');
        }

        return $assignment;
    }
}
