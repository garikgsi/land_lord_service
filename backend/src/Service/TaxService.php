<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\TaxInput;
use App\Entity\ObjectTax;
use App\Entity\ObjectTaxAccrual;
use App\Entity\Period;
use App\Entity\Tax;
use App\Exception\InputException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class TaxService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<Tax> */
    public function list(string $query = '', ?int $excludeLinkedObjectId = null): array
    {
        $list = $this->em->getRepository(Tax::class)->createQueryBuilder('t')
            ->orderBy('t.name', 'ASC')
            ->addOrderBy('t.id', 'ASC');
        if ('' !== trim($query)) {
            $list->andWhere('LOWER(t.name) LIKE :query')->setParameter('query', '%'.mb_strtolower(trim($query)).'%');
        }
        if (null !== $excludeLinkedObjectId) {
            $linked = $this->em->createQueryBuilder()
                ->select('a.id')
                ->from(ObjectTax::class, 'a')
                ->where('IDENTITY(a.tax) = t.id AND a.object = :objectId AND a.isDeleted = false');
            $list->andWhere($list->expr()->not($list->expr()->exists($linked->getDQL())))
                ->setParameter('objectId', $excludeLinkedObjectId);
        }

        try {
            return $list->getQuery()->getResult();
        } catch (TableNotFoundException $exception) {
            throw new ConflictHttpException('Имущественные начисления станут доступны после обновления базы данных.', $exception);
        }
    }

    public function get(int $id): Tax
    {
        try {
            return $this->em->find(Tax::class, $id)
                ?? throw new NotFoundHttpException('Тип начисления не найден.');
        } catch (TableNotFoundException $exception) {
            throw new ConflictHttpException('Имущественные начисления станут доступны после обновления базы данных.', $exception);
        }
    }

    /** @return list<int> */
    public function lockedTypeIds(?Tax $type = null): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(a.tax)')
            ->from(ObjectTaxAccrual::class, 'e')
            ->join('e.objectTax', 'a');
        if (null !== $type) {
            $query->where('a.tax = :type')->setParameter('type', $type);
        }

        try {
            return array_map('intval', $query->getQuery()->getSingleColumnResult());
        } catch (TableNotFoundException $exception) {
            throw new ConflictHttpException('Имущественные начисления станут доступны после обновления базы данных.', $exception);
        }
    }

    public function save(TaxInput $input, ?Tax $type = null): Tax
    {
        if ($input->paymentDueLastDay && null !== $input->paymentDueDay) {
            throw new InputException('paymentDueDay', 'Укажите число или выберите последний день месяца.');
        }

        return $this->em->wrapInTransaction(function () use ($type, $input): Tax {
            if (null !== $type) {
                $this->em->refresh($type, LockMode::PESSIMISTIC_WRITE);
                if ($type->period->calendarPeriod() !== $input->period && [] !== $this->lockedTypeIds($type)) {
                    throw new InputException('period', 'Периодичность нельзя изменить после первого начисления по этому типу.');
                }
            }

            $type ??= new Tax();
            $type->name = trim($input->name);
            if (!isset($type->period) || $type->period->calendarPeriod() !== $input->period) {
                $type->period = $this->em->getReference(Period::class, Period::idFor($input->period));
            }
            $type->paymentOrder = $input->paymentOrder;
            $type->paymentDueDay = $input->paymentDueDay;
            $type->paymentDueLastDay = $input->paymentDueLastDay;
            $this->em->persist($type);

            return $type;
        });
    }
}
