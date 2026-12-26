<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ObjectTaxInput;
use App\Entity\Contractor;
use App\Entity\ObjectTax;
use App\Entity\RentalObject;
use App\Entity\Tax;
use App\Exception\InputException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ObjectTaxService
{
    public function __construct(
        private EntityManagerInterface $em,
        private TaxService $types,
        private ContractorService $providers,
    ) {
    }

    /** @return list<ObjectTax> */
    public function list(?RentalObject $object = null): array
    {
        $this->checkObject($object);
        $query = $this->em->createQueryBuilder()
            ->select('a', 'o', 't', 'p')
            ->from(ObjectTax::class, 'a')
            ->join('a.object', 'o')
            ->join('a.tax', 't')
            ->join('a.contractor', 'p')
            ->where('o.isDeleted = false')
            ->orderBy('o.name', 'ASC')
            ->addOrderBy('t.name', 'ASC')
            ->addOrderBy('a.id', 'ASC');
        if (null !== $object) {
            $query->andWhere('a.object = :object AND a.isDeleted = false')->setParameter('object', $object);
        }

        try {
            return $query->getQuery()->getResult();
        } catch (TableNotFoundException|InvalidFieldNameException $exception) {
            throw $this->schemaUnavailable($exception);
        }
    }

    public function get(RentalObject $object, int $id): ObjectTax
    {
        $this->checkObject($object);

        try {
            return $this->em->getRepository(ObjectTax::class)->findOneBy(['id' => $id, 'object' => $object])
                ?? throw new NotFoundHttpException('Тип начисления не привязан к этому объекту.');
        } catch (TableNotFoundException|InvalidFieldNameException $exception) {
            throw $this->schemaUnavailable($exception);
        }
    }

    public function save(RentalObject $object, ObjectTaxInput $input, ?ObjectTax $assignment = null): ObjectTax
    {
        $this->checkObject($object);
        if (null === $assignment && null === $input->taxId) {
            throw new InputException('taxId', 'Выберите тип начисления.');
        }

        $start = new \DateTimeImmutable($input->validFrom);
        $end = null === $input->validUntil ? null : new \DateTimeImmutable($input->validUntil);
        if (null !== $end && $end < $start) {
            throw new InputException('validUntil', 'Дата окончания должна быть не раньше даты начала.');
        }

        try {
            return $this->em->wrapInTransaction(function () use ($object, $input, $assignment, $start, $end): ObjectTax {
                $provider = $this->providers->find($input->contractorId)
                    ?? throw new InputException('contractorId', 'Получатель платежа не найден.');
                SoftDeletionGuard::assertActive($this->em, $object, $provider);
                if (null === $assignment) {
                    $assignment = $this->link($object, $this->types->get($input->taxId), $provider);
                } else {
                    $this->em->refresh($assignment, LockMode::PESSIMISTIC_WRITE);
                    if ($assignment->isDeleted()) {
                        throw new NotFoundHttpException('Тип начисления не привязан к этому объекту.');
                    }
                    if (null !== $input->taxId && $input->taxId !== $assignment->tax->id) {
                        throw new InputException('taxId', 'Тип существующей привязки изменить нельзя.');
                    }
                }
                $assignment->contractor = $provider;
                $assignment->active = $input->active;
                $assignment->validFrom = $start;
                $assignment->validUntil = $end;

                return $assignment;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw new ConflictHttpException('Этот тип начисления уже привязан к объекту.', $exception);
        } catch (TableNotFoundException|InvalidFieldNameException $exception) {
            throw $this->schemaUnavailable($exception);
        }
    }

    public function unlink(ObjectTax $assignment): void
    {
        $this->em->wrapInTransaction(function () use ($assignment): void {
            SoftDeletionGuard::assertActive($this->em, $assignment->object);
            $this->em->refresh($assignment, LockMode::PESSIMISTIC_WRITE);
            $assignment->markDeleted();
        });
    }

    private function link(RentalObject $object, Tax $type, Contractor $provider): ObjectTax
    {
        $assignment = $this->em->getRepository(ObjectTax::class)->findOneBy(['object' => $object, 'tax' => $type]);
        if (null === $assignment) {
            $assignment = new ObjectTax($object, $type, $provider);
            $this->em->persist($assignment);

            return $assignment;
        }

        $this->em->refresh($assignment, LockMode::PESSIMISTIC_WRITE);
        if (!$assignment->isDeleted()) {
            throw new ConflictHttpException('Этот тип начисления уже привязан к объекту.');
        }
        $assignment->restore();

        return $assignment;
    }

    private function checkObject(?RentalObject $object): void
    {
        if ($object?->isDeleted()) {
            throw new NotFoundHttpException('Объект не найден.');
        }
    }

    private function schemaUnavailable(TableNotFoundException|InvalidFieldNameException $exception): ConflictHttpException
    {
        return new ConflictHttpException('Имущественные начисления станут доступны после обновления базы данных.', $exception);
    }
}
