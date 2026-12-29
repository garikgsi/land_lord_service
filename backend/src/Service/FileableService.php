<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Fileable;
use App\Entity\FilePurpose;
use App\Entity\FileStorageLocation;
use App\Entity\User;
use App\Exception\InputException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class FileableService
{
    public const MAX_FILE_BYTES = 20 * 1024 * 1024;

    private const INVALID_FILENAME_CHARACTERS = '~[\x00-\x1f\x7f/\\\\]~';

    public function __construct(
        private EntityManagerInterface $em,
        private Filesystem $files,
        #[Autowire('%kernel.project_dir%/var')]
        private string $directory,
    ) {
    }

    /** @return list<Fileable> */
    public function list(object $owner, bool $showDeleted = false): array
    {
        return $this->forOwner($owner, FilePurpose::Attachment, $showDeleted)
            ->addOrderBy('f.id', 'DESC')
            ->getQuery()->getResult();
    }

    public function forOwner(object $owner, FilePurpose $purpose, bool $showDeleted = false): QueryBuilder
    {
        $identity = $this->identity($owner);

        return $this->query($identity['entityType'], $purpose, $showDeleted)
            ->andWhere('f.entityId = :entityId')
            ->setParameter('entityId', $identity['entityId']);
    }

    /** @param class-string $ownerClass */
    public function resolvePublicId(
        string $ownerClass,
        FilePurpose $purpose,
        int $id,
        ?int $ownerId = null,
        bool $showDeleted = false,
        LockMode $lock = LockMode::NONE,
    ): Fileable {
        $table = $this->em->getClassMetadata($ownerClass)->getTableName();
        $query = $this->query($table, $purpose, $showDeleted)
            ->andWhere('f.legacyId = :id OR (f.legacyId IS NULL AND f.id = :id)')
            ->setParameter('id', $id);
        if (null !== $ownerId) {
            $query->andWhere('f.entityId = :ownerId')->setParameter('ownerId', (string) $ownerId);
        }

        return $query->getQuery()->setLockMode($lock)->getOneOrNullResult()
            ?? throw new NotFoundHttpException('Файл не найден.');
    }

    private function query(string $entityType, FilePurpose $purpose, bool $showDeleted): QueryBuilder
    {
        return $this->em->getRepository(Fileable::class)->createQueryBuilder('f', showDeleted: $showDeleted)
            ->andWhere('f.entityType = :entityType AND f.purpose = :purpose')
            ->setParameter('entityType', $entityType)
            ->setParameter('purpose', $purpose->value);
    }

    public function store(
        object $owner,
        ?UploadedFile $upload,
        FilePurpose $purpose = FilePurpose::Attachment,
        ?\DateTimeImmutable $documentDate = null,
        ?User $uploadedBy = null,
        string $mimeType = 'application/octet-stream',
        ?string $downloadName = null,
    ): Fileable {
        $identity = $this->identity($owner);
        if (null === $upload || !$upload->isValid()) {
            throw new InputException('file', 'Выберите файл для загрузки.');
        }
        $size = $upload->getSize();
        if (false === $size || $size > self::MAX_FILE_BYTES) {
            throw new InputException('file', 'Размер файла не должен превышать 20 МБ.');
        }

        $sourceName = preg_replace(self::INVALID_FILENAME_CHARACTERS, '', $upload->getClientOriginalName()) ?: 'document';
        $originalName = null === $downloadName ? $sourceName : $this->nameWithExtension($downloadName, $sourceName);
        $storageName = bin2hex(random_bytes(24));
        $file = new Fileable($identity['entityType'], $identity['entityId'], $originalName, $storageName, $mimeType, $size, $purpose, $documentDate, $uploadedBy);
        $path = $this->storagePath($file);
        $this->files->mkdir(dirname($path), 0700);
        $upload->move(dirname($path), $storageName);
        try {
            $this->em->persist($file);
            $this->em->flush();
        } catch (\Throwable $exception) {
            $this->files->remove($path);
            throw $exception;
        }

        return $file;
    }

    public function rename(object $owner, int $id, string $name): Fileable
    {
        $file = $this->forOwner($owner, FilePurpose::Attachment)
            ->andWhere('f.id = :id')
            ->setParameter('id', $id)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult()
            ?? throw new NotFoundHttpException('Файл не найден.');
        $file->rename($this->nameWithExtension($name, $file->originalName));
        $this->em->flush();

        return $file;
    }

    private function nameWithExtension(string $name, string $sourceName): string
    {
        $dot = strrpos($sourceName, '.');
        $filename = $name;
        if (false !== $dot && 0 < $dot && $dot < strlen($sourceName) - 1) {
            $extension = substr($sourceName, $dot);
            $length = strlen($extension);
            $stem = 0 === strcasecmp(substr($name, -$length), $extension) ? substr($name, 0, -$length) : $name;
            $filename = $stem.$extension;
        }

        if (in_array(trim($name), ['', '.', '..'], true)
            || 0 !== preg_match(self::INVALID_FILENAME_CHARACTERS.'u', $filename)
            || mb_strlen($filename, 'UTF-8') > 255
        ) {
            throw new InputException('name', 'Укажите название файла до 255 символов с учётом расширения, без разделителей пути и управляющих символов.');
        }

        return $filename;
    }

    public function getForDownload(object $owner, int $id): Fileable
    {
        return $this->em->getRepository(Fileable::class)->findOneBy([
            ...$this->identity($owner), 'id' => $id, 'purpose' => FilePurpose::Attachment->value,
        ]) ?? throw new NotFoundHttpException('Файл не найден.');
    }

    public function path(Fileable $file): string
    {
        $path = $this->storagePath($file);
        if (!is_file($path)) {
            throw new NotFoundHttpException('Файл не найден.');
        }

        return $path;
    }

    public function removeContents(Fileable $file): void
    {
        $this->files->remove($this->storagePath($file));
    }

    private function storagePath(Fileable $file): string
    {
        $pattern = FileStorageLocation::Fileable === $file->storageLocation
            ? '/^[a-f0-9]{48}$/D'
            : '/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D';
        if (1 !== preg_match($pattern, $file->storageName)) {
            throw new NotFoundHttpException('Файл не найден.');
        }
        $directory = match ($file->storageLocation) {
            FileStorageLocation::Fileable => 'contract-files/fileable',
            FileStorageLocation::Contract => 'contract-files',
            FileStorageLocation::Egrn => 'contract-files/egrn',
            FileStorageLocation::Avatar => 'avatars',
        };

        return $this->directory.'/'.$directory.'/'.$file->storageName;
    }

    public function delete(object $owner, int $id): void
    {
        $this->markDeleted($this->getForDownload($owner, $id));
    }

    public function markDeleted(Fileable $file): void
    {
        $file->markDeleted();
        $this->em->flush();
    }

    /** @param class-string $ownerClass */
    public function restore(string $ownerClass, FilePurpose $purpose, int $id, ?int $ownerId = null): void
    {
        $this->em->wrapInTransaction(function () use ($ownerClass, $purpose, $id, $ownerId): void {
            $file = $this->resolvePublicId($ownerClass, $purpose, $id, $ownerId, showDeleted: true, lock: LockMode::PESSIMISTIC_WRITE);
            if (!$file->isDeleted()) {
                return;
            }
            $owner = $this->em->find($ownerClass, (int) $file->entityId);
            if (null === $owner) {
                throw new ConflictHttpException('Сначала восстановите связанную запись.');
            }
            SoftDeletionGuard::assertActive($this->em, $owner);
            $file->restore();
        });
    }

    /** @return array{entityType: string, entityId: string} */
    private function identity(object $owner): array
    {
        if (!$this->em->contains($owner)) {
            throw new \InvalidArgumentException('A managed, saved entity is required for attachments.');
        }

        $metadata = $this->em->getClassMetadata($owner::class);
        $id = $this->identifier($owner, $metadata);
        if (mb_strlen($id) > 255) {
            throw new \InvalidArgumentException('The entity identifier exceeds the attachment key length.');
        }

        return ['entityType' => $metadata->getTableName(), 'entityId' => $id];
    }

    private function identifier(object $entity, ClassMetadata $metadata): string
    {
        $values = $metadata->getIdentifierValues($entity);
        $fields = $metadata->getIdentifierFieldNames();
        if ([] === $values || count($values) !== count($fields)) {
            throw new \InvalidArgumentException('The entity identifier has not been assigned.');
        }

        $parts = [];
        foreach ($fields as $field) {
            $value = $values[$field];
            if (is_object($value) && $metadata->hasAssociation($field)) {
                $value = $this->identifier($value, $this->em->getClassMetadata($value::class));
            } elseif ($value instanceof \BackedEnum) {
                $value = $value->value;
            }
            if ((!is_int($value) && !is_string($value) && !$value instanceof \Stringable) || '' === (string) $value) {
                throw new \InvalidArgumentException('The entity identifier must have a scalar representation.');
            }
            $parts[] = (string) $value;
        }

        return 1 === count($parts) ? $parts[0] : json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
