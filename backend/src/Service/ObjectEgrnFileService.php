<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ObjectEgrnFile;
use App\Entity\RentalObject;
use App\Entity\User;
use App\Exception\InputException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ObjectEgrnFileService
{
    public function __construct(
        private EntityManagerInterface $em,
        private Filesystem $files,
        #[Autowire('%kernel.project_dir%/var/contract-files/egrn')]
        private string $directory,
    ) {
    }

    public function list(RentalObject $object, bool $showDeleted = false, ?string $sort = null): array
    {
        $query = $this->em->getRepository(ObjectEgrnFile::class)->createQueryBuilder('f', showDeleted: $showDeleted)->andWhere('f.object = :object')->setParameter('object', $object);
        ListSort::apply($query, $sort, ['name' => 'LOWER(f.name)', 'date' => 'f.date']);

        return $query->addOrderBy('f.date', 'DESC')->addOrderBy('f.id', 'DESC')->getQuery()->getResult();
    }

    public function store(RentalObject $object, User $author, string $inputDate, ?UploadedFile $upload): ObjectEgrnFile
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $inputDate) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $inputDate) : false;
        if (!$date || $date->format('Y-m-d') !== $inputDate || $date->format('Y') === '0000') {
            throw new InputException('date', 'Укажите корректную дату.');
        }
        if (!$upload?->isValid() || $upload->getSize() > 20 * 1024 * 1024) {
            throw new InputException('file', 'Выберите файл размером до 20 МБ.');
        }
        $key = bin2hex(random_bytes(24));
        $name = preg_replace('/[\x00-\x1f\x7f\/\\\\]/', '', $upload->getClientOriginalName()) ?: 'document';
        $file = new ObjectEgrnFile($object, $author, $date, $name, $key);
        $this->files->mkdir($this->directory, 0700);
        $upload->move($this->directory, $key);
        try {
            $this->em->persist($file);
            $this->em->flush();
        } catch (\Throwable $exception) {
            $this->files->remove($this->directory.'/'.$key);
            throw $exception;
        }

        return $file;
    }

    public function getForDownload(RentalObject $object, int $id): ObjectEgrnFile
    {
        $file = $this->em->find(ObjectEgrnFile::class, $id);
        if (null === $file || $file->object->getId() !== $object->getId()) {
            throw new NotFoundHttpException('Файл не найден.');
        }

        return $file;
    }

    public function path(ObjectEgrnFile $file): string
    {
        $path = $this->directory.'/'.$file->storageName;
        if (!is_file($path)) {
            throw new NotFoundHttpException('Файл не найден.');
        }

        return $path;
    }

    public function delete(ObjectEgrnFile $file): void
    {
        $file->markDeleted();
        $this->em->flush();
    }
}
