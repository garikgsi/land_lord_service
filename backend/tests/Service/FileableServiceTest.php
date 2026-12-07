<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\CalendarEvent;
use App\Entity\Contract;
use App\Entity\ContractAccrual;
use App\Entity\ContractPayment;
use App\Entity\ContractPaymentAllocation;
use App\Entity\Fileable;
use App\Entity\User;
use App\Repository\RegistryRepository;
use App\Service\FileableService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class FileableServiceTest extends KernelTestCase
{
    public function testSameIdentifierOnDifferentEntitiesDoesNotShareAttachments(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('fileable-owner@example.test');
        $event = new CalendarEvent($user, 'Событие', new \DateTimeImmutable('2026-12-10'));
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 41);
        (new \ReflectionProperty(CalendarEvent::class, 'id'))->setValue($event, 41);
        $file = new Fileable('personal_calendar_events', '41', 'fixture.txt', str_repeat('a', 48), 'application/octet-stream', 7);

        $repository = $this->createMock(RegistryRepository::class);
        $repository->expects(self::exactly(2))->method('findOneBy')->willReturnCallback(
            static fn (array $identity): ?Fileable => [
                'entityType' => 'personal_calendar_events',
                'entityId' => '41',
                'id' => 7,
                'purpose' => 'attachment',
            ] === $identity ? $file : null,
        );
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('contains')->willReturn(true);
        $manager->method('getClassMetadata')->willReturnCallback($em->getClassMetadata(...));
        $manager->expects(self::exactly(2))->method('getRepository')->with(Fileable::class)->willReturn($repository);
        $files = new FileableService($manager, new Filesystem(), sys_get_temp_dir());

        self::assertSame($file, $files->getForDownload($event, 7));
        $this->expectException(NotFoundHttpException::class);
        $files->getForDownload($user, 7);
    }

    public function testCompositeIdentifierUsesBothAssociatedEntityIdentifiers(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('fileable-owner@example.test');
        $contract = (new \ReflectionClass(Contract::class))->newInstanceWithoutConstructor();
        $date = new \DateTimeImmutable('2026-12-10');
        $payment = new ContractPayment($contract, $user, $date, '15');
        $accrual = new ContractAccrual($contract, $date, $date, $date, '15', '15');
        (new \ReflectionProperty(ContractPayment::class, 'id'))->setValue($payment, 7);
        (new \ReflectionProperty(ContractAccrual::class, 'id'))->setValue($accrual, 8);
        $allocation = new ContractPaymentAllocation($payment, $accrual, '15');
        $key = '["7","8"]';
        $file = new Fileable('contract_payment_allocations', $key, 'fixture.txt', str_repeat('a', 48), 'application/octet-stream', 7);

        $repository = $this->createMock(RegistryRepository::class);
        $repository->expects(self::once())->method('findOneBy')->with([
            'entityType' => 'contract_payment_allocations',
            'entityId' => $key,
            'id' => 1,
            'purpose' => 'attachment',
        ])->willReturn($file);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::once())->method('contains')->with($allocation)->willReturn(true);
        $manager->method('getClassMetadata')->willReturnCallback($em->getClassMetadata(...));
        $manager->expects(self::once())->method('getRepository')->with(Fileable::class)->willReturn($repository);
        $files = new FileableService($manager, new Filesystem(), sys_get_temp_dir());

        self::assertSame($file, $files->getForDownload($allocation, 1));
    }

    public function testFailedDatabaseWriteRemovesUploadedFile(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('fileable-owner@example.test');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 41);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::once())->method('contains')->with($user)->willReturn(true);
        $manager->method('getClassMetadata')->willReturn($em->getClassMetadata(User::class));
        $manager->expects(self::once())->method('persist')->with(self::callback(static fn (Fileable $file): bool => 'users' === $file->entityType
            && '41' === $file->entityId
            && 'fixture.txt' === $file->originalName
            && 7 === $file->sizeBytes));
        $manager->expects(self::once())->method('flush')->willThrowException(new \RuntimeException('Database unavailable'));

        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir().'/lls-fileable-'.bin2hex(random_bytes(8));
        $filesystem->mkdir($directory, 0700);
        try {
            $source = $directory.'/source';
            $filesystem->dumpFile($source, 'fixture');
            $files = new FileableService($manager, $filesystem, $directory.'/private');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Database unavailable');
            try {
                $files->store($user, new UploadedFile($source, 'fixture.txt', 'text/plain', test: true));
            } finally {
                self::assertSame([], glob($directory.'/private/contract-files/fileable/*'));
            }
        } finally {
            $filesystem->remove($directory);
        }
    }
}
