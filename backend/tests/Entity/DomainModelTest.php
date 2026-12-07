<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Dto\ContractAmendmentInput;
use App\Dto\ContractInput;
use App\Entity\Contract;
use App\Entity\ContractAccrual;
use App\Entity\ContractAccrualCorrection;
use App\Entity\Fileable;
use App\Entity\ContractPayment;
use App\Entity\ContractType;
use App\Entity\LandLord;
use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterVerification;
use App\Entity\ObjectMeter;
use App\Entity\ObjectUnityProvider;
use App\Entity\Ownership;
use App\Entity\RentalObject;
use App\Entity\Renter;
use App\Entity\RenterContact;
use App\Entity\Space;
use App\Entity\SpaceMeter;
use App\Entity\Unity;
use App\Entity\UnityProvider;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DomainModelTest extends KernelTestCase
{
    public function testRenewalIndexationIsAnOptionalStoredContractTerm(): void
    {
        self::bootKernel();
        $serializer = static::getContainer()->get('serializer');
        $metadata = static::getContainer()->get(EntityManagerInterface::class)->getClassMetadata(Contract::class);
        $owner = new LandLord('Owner');
        $space = new Space(new RentalObject($owner, '100', 'Object', 'Address'), 'Space', '20');
        $renter = new Renter(new Ownership('ИП'), 'Renter');
        $date = new \DateTimeImmutable('2026-12-01');
        $contract = new Contract($space, $renter, $owner, new ContractType('Аренда'), '1500', $date, $date, 'N1', '1500');

        self::assertFalse($contract->isIndexationOnRenewal());
        self::assertSame('indexation_on_renewal', $metadata->getColumnName('indexationOnRenewal'));
        foreach ([ContractInput::class, ContractAmendmentInput::class] as $inputClass) {
            self::assertNull($serializer->deserialize('{}', $inputClass, 'json')->indexationOnRenewal);
            foreach ([true, false] as $value) {
                $input = $serializer->deserialize(json_encode(['indexationOnRenewal' => $value], JSON_THROW_ON_ERROR), $inputClass, 'json');
                $contract->setIndexationOnRenewal($input->indexationOnRenewal);
                self::assertSame($value, $metadata->getFieldValue($contract, 'indexationOnRenewal'));
                self::assertSame('1500', $contract->getMonthlyPayment());
            }
        }
    }

    public function testLinkedModelsRoundTripWithExactDecimalsAndImmutableDates(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        if (!str_ends_with($connection->getDatabase(), '_test')) {
            throw new \LogicException('A separate test database is required.');
        }
        $connection->beginTransaction();
        try {
            $author = new User('orm-roundtrip@test.example');
            $landLord = new LandLord('Арендодатель');
            $object = new RentalObject($landLord, '200.12345678901234567890123456789', 'Объект', 'Адрес');
            $space = new Space($object, 'Space', '100.01');
            $renter = new Renter($em->find(Ownership::class, 1), 'Арендатор');
            $start = new \DateTimeImmutable('2026-11-01');
            $end = new \DateTimeImmutable('2026-11-30');
            $contract = new Contract($space, $renter, $landLord, $em->find(ContractType::class, 1), '0', $end, $start, 'N1', '10000.12345678901234567890123456789');
            $unity = new Unity('Вода', true);
            $provider = new UnityProvider('Поставщик');
            $meter = new Meter($unity, $start, 100, $end);
            $spaceMeter = new Meter($unity, $start, 0, new \DateTimeImmutable('2027-01-01'));
            $reading = new MeterReading($meter, new \DateTimeImmutable('2026-11-20 12:00:00'), 150);
            $accrual = new ContractAccrual($contract, $start, $start, $end, $contract->getMonthlyPayment(), '10000.12');
            $correction = new ContractAccrualCorrection($accrual, $start, $end, $contract->getMonthlyPayment(), '0', $author);
            $entities = [
                $author, $landLord, $object, $space, $renter, $contract, $unity,
                $provider, $meter, $spaceMeter, $reading, $accrual, $correction,
                new RenterContact($renter, 'Имя'),
                new ObjectUnityProvider($provider, $object, $unity),
                new ObjectMeter($object, $meter),
                new SpaceMeter($space, $spaceMeter),
                new MeterVerification($meter, $start, $end),
                new ContractPayment($contract, $author, $start, '100.001'),
            ];
            foreach ($entities as $entity) {
                $em->persist($entity);
            }
            $em->flush();
            $file = new Fileable('contracts', (string) $contract->getId(), 'test.pdf', bin2hex(random_bytes(24)), 'application/pdf', 12);
            $em->persist($file);
            $em->flush();
            self::assertNotNull($file->getId());
            $id = $correction->getId();
            $em->clear();
            $stored = $em->find(ContractAccrualCorrection::class, $id);
            $storedContract = $stored->getContractAccrual()->getContract();

            self::assertSame(['0', '10000.12345678901234567890123456789', '200.12345678901234567890123456789', 'Арендатор', '2026-11-01', 25], [
                $stored->getAmount(), $storedContract->getMonthlyPayment(),
                $storedContract->getSpace()->getObject()->getSquare(),
                $storedContract->getRenter()->getName(),
                $storedContract->getContractDate()->format('Y-m-d'),
                $storedContract->getSpace()->getObject()->getReadingDay(),
            ]);
        } finally {
            $connection->rollBack();
        }
    }
}
