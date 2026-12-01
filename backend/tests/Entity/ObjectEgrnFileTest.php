<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\LandLord;
use App\Entity\RentalObject;
use App\Entity\User;
use App\Service\ObjectEgrnFileService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ObjectEgrnFileTest extends TestCase
{
    public function testFileRoundTripAndDeletionRights(): void
    {
        $fs = new Filesystem();
        $dir = sys_get_temp_dir().'/egrn-'.bin2hex(random_bytes(8));
        $fs->mkdir($dir);
        try {
            $fs->dumpFile($dir.'/input', 'sample document');
            $service = new ObjectEgrnFileService($this->createStub(EntityManagerInterface::class), $fs, $dir.'/storage');
            $owner = new User('owner@example.com');
            $other = new User('other@example.com');
            $object = new RentalObject(new LandLord('Owner'), '100', 'Object', 'Address');
            $file = $service->store($object, $owner, '2026-11-30', new UploadedFile($dir.'/input', 'Выписка.docx', test: true));
            $path = $service->path($file);

            self::assertSame('sample document', file_get_contents($path));
            self::assertSame('Выписка.docx', $file->name);
            self::assertTrue($file->canDelete($owner, false));
            self::assertFalse($file->canDelete($other, false));
            self::assertTrue($file->canDelete($other, true));
            $service->delete($file);
            self::assertTrue($file->isDeleted());
            self::assertFileExists($path);
            $file->restore();
            self::assertFalse($file->isDeleted());
            self::assertSame('sample document', file_get_contents($service->path($file)));
        } finally {
            $fs->remove($dir);
        }
    }
}
