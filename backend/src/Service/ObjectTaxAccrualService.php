<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Dto\ObjectTaxAccrualInput;
use App\Dto\ObjectTaxPeriod;
use App\Entity\ObjectTax;
use App\Entity\ObjectTaxAccrual;
use App\Entity\User;
use App\Exception\InputException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ObjectTaxAccrualService
{
    public const string CREATION_EVENT = 'object_tax.accrual';

    public function __construct(
        private EntityManagerInterface $em,
        private ObjectTaxPaymentService $payments,
        private ClockInterface $clock,
        private RoleCalendarService $calendar,
    ) {
    }

    /**
     * @param list<ObjectTax> $assignments
     *
     * @return array<int, list<ObjectTaxAccrual>>
     */
    public function byObjectTax(array $assignments): array
    {
        if ([] === $assignments) {
            return [];
        }

        $grouped = [];
        foreach ($this->em->getRepository(ObjectTaxAccrual::class)->findBy(['objectTax' => $assignments]) as $accrual) {
            $grouped[$accrual->objectTax->id][] = $accrual;
        }

        return $grouped;
    }

    /** @return list<ObjectTaxAccrual> */
    public function dueBetween(\DateTimeImmutable $from, \DateTimeImmutable $through): array
    {
        return $this->em->getRepository(ObjectTaxAccrual::class)->createQueryBuilder('a')
            ->join('a.objectTax', 'assignment')->addSelect('assignment')
            ->join('assignment.object', 'o')->addSelect('o')
            ->join('assignment.tax', 't')->addSelect('t')
            ->where('o.isDeleted = false AND a.paymentDueDate BETWEEN :from AND :through')
            ->setParameter('from', $from)->setParameter('through', $through)
            ->orderBy('a.paymentDueDate', 'ASC')->addOrderBy('a.id', 'ASC')
            ->getQuery()->getResult();
    }

    public function get(ObjectTax $assignment, int $id): ObjectTaxAccrual
    {
        return $this->em->getRepository(ObjectTaxAccrual::class)->findOneBy(['id' => $id, 'objectTax' => $assignment])
            ?? throw new NotFoundHttpException('Начисление не найдено.');
    }

    /**
     * @param list<ObjectTaxAccrual> $accruals
     *
     * @return list<ObjectTaxPeriod>
     */
    public function periods(ObjectTax $assignment, array $accruals, \DateTimeImmutable $today): array
    {
        $type = $assignment->tax;
        $periods = [];
        foreach ($accruals as $accrual) {
            $periods[$accrual->periodStart->format('Y-m-d')] = new ObjectTaxPeriod(
                $accrual->periodStart,
                $accrual->coverageStart,
                $accrual->periodEnd,
                $accrual->expectedOn,
                $accrual->paymentDueDate,
                $accrual,
            );
        }

        if (!$assignment->isDeleted() && $assignment->active && $assignment->validFrom <= $today) {
            $end = min($today, $assignment->validUntil ?? $today);
            for ($start = $type->period->calendarPeriod()->start($assignment->validFrom); $start <= $end; $start = $type->period->calendarPeriod()->next($start)) {
                $periods[$start->format('Y-m-d')] ??= $this->period($assignment, $start);
            }
        }
        krsort($periods);

        return array_values($periods);
    }

    public function create(ObjectTax $assignment, ObjectTaxAccrualInput $input, User $actor): ObjectTaxAccrual
    {
        return $this->em->wrapInTransaction(function () use ($assignment, $input, $actor): ObjectTaxAccrual {
            SoftDeletionGuard::assertActive($this->em, $assignment->object, $assignment);
            $type = $assignment->tax;
            $this->em->refresh($type, LockMode::PESSIMISTIC_WRITE);
            $start = new \DateTimeImmutable($input->periodStart);
            if ($start != $type->period->calendarPeriod()->start($start)) {
                throw new InputException('periodStart', 'Укажите дату начала календарного периода.');
            }
            $today = $this->payments->today();
            if (!$assignment->active || $start > $today || $assignment->validFrom > $today
                || $type->period->calendarPeriod()->next($start) <= $assignment->validFrom
                || (null !== $assignment->validUntil && $start > $assignment->validUntil)) {
                throw new InputException('periodStart', 'Для этого типа начисление за выбранный период недоступно.');
            }
            if (null !== $this->em->getRepository(ObjectTaxAccrual::class)->findOneBy(['objectTax' => $assignment, 'periodStart' => $start])) {
                throw new ConflictHttpException('Начисление за выбранный период уже существует.');
            }

            $period = $this->period($assignment, $start);
            $accrual = new ObjectTaxAccrual(
                $assignment,
                $period->periodStart,
                $period->coverageStart,
                $period->periodEnd,
                $period->expectedOn,
                new \DateTimeImmutable($input->paymentDueDate),
                $input->amount,
                $actor,
                $this->clock->now(),
            );
            $payment = null === $input->payment ? null : $this->payments->prepare($accrual, $input->payment, $actor);
            $this->em->persist($accrual);
            if (null !== $payment) {
                $this->em->persist($payment);
            }

            $this->calendar->completeForChange(
                CalendarScope::Accountant,
                self::CREATION_EVENT,
                'object-tax',
                $assignment->id,
                $actor,
                eventKey: self::creationEventKey($assignment, $start),
            );

            return $accrual;
        });
    }

    public static function creationEventKey(ObjectTax $assignment, \DateTimeImmutable $start): string
    {
        return self::CREATION_EVENT.':'.$assignment->id.':'.$start->format('Y-m-d');
    }

    private function period(ObjectTax $assignment, \DateTimeImmutable $start): ObjectTaxPeriod
    {
        $type = $assignment->tax;
        $end = $type->period->calendarPeriod()->next($start)->modify('-1 day');

        return new ObjectTaxPeriod(
            $start,
            max($start, $assignment->validFrom),
            min($end, $assignment->validUntil ?? $end),
            $assignment->creationDate($start),
            $type->suggestedDueDate($start),
        );
    }
}
