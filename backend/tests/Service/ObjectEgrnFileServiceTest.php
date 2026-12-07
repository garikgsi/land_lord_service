<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Fileable;
use App\Entity\FilePurpose;
use App\Entity\LandLord;
use App\Entity\RentalObject;
use App\Entity\User;
use App\Service\FileableService;
use App\Service\ObjectEgrnFileService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ObjectEgrnFileServiceTest extends KernelTestCase
{
    public function testStoresDocumentDateAndAuthorWithThePolymorphicFile(): void
    {
        self::bootKernel();
        $metadata = static::getContainer()->get(EntityManagerInterface::class)->getClassMetadata(RentalObject::class);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('contains')->willReturn(true);
        $em->method('getClassMetadata')->willReturn($metadata);
        $owner = new User('owner@example.test');
        $object = new RentalObject(new LandLord('Owner'), '100', 'Object', 'Address');
        (new \ReflectionProperty(RentalObject::class, 'id'))->setValue($object, 10);
        $em->expects(self::once())->method('persist')->with(self::callback(static fn (Fileable $file): bool => FilePurpose::Egrn === $file->purpose
            && 'objects' === $file->entityType
            && '10' === $file->entityId
            && $owner === $file->uploadedBy
            && '2026-11-30' === $file->documentDate?->format('Y-m-d')));

        $fs = new Filesystem();
        $dir = sys_get_temp_dir().'/egrn-'.bin2hex(random_bytes(8));
        try {
            $fs->dumpFile($dir.'/input', 'sample document');
            $files = new FileableService($em, $fs, $dir.'/storage');
            $file = (new ObjectEgrnFileService($files))->store($object, $owner, '2026-11-30', new UploadedFile($dir.'/input', 'Выписка.docx', test: true));
            $path = $files->path($file);

            self::assertSame('sample document', file_get_contents($path));
            self::assertSame('Выписка.docx', $file->originalName);
            $files->markDeleted($file);
            self::assertTrue($file->isDeleted());
            self::assertFileExists($path);
        } finally {
            $fs->remove($dir);
        }
    }
}
