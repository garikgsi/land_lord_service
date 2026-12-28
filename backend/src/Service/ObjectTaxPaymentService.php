<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Dto\ObjectTaxBalance;
use App\Dto\ObjectTaxPaymentInput;
use App\Entity\ObjectTaxAccrual;
use App\Entity\ObjectTaxPayment;
use App\Entity\User;
use App\Exception\InputException;
use App\Notification\NotificationKind;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ObjectTaxPaymentService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private RoleCalendarService $calendar,
    ) {
    }

    /**
     * @param list<ObjectTaxAccrual> $accruals
     *
     * @return array<int, list<ObjectTaxPayment>>
     */
    public function byAccrual(array $accruals): array
    {
        if ([] === $accruals) {
            return [];
        }

        $payments = $this->em->createQueryBuilder()
            ->select('p', 'u')->from(ObjectTaxPayment::class, 'p')
            ->join('p.createdBy', 'u')
            ->where('p.objectTaxAccrual IN (:accruals)')->setParameter('accruals', $accruals)
            ->andWhere('p.isDeleted = false')
            ->orderBy('p.paymentDate', 'DESC')->addOrderBy('p.id', 'DESC')
            ->getQuery()->getResult();

        $grouped = [];
        foreach ($payments as $payment) {
            $grouped[$payment->objectTaxAccrual->id][] = $payment;
        }

        return $grouped;
    }

    public function create(ObjectTaxAccrual $accrual, ObjectTaxPaymentInput $input, User $actor): ObjectTaxPayment
    {
        return $this->em->wrapInTransaction(function () use ($accrual, $input, $actor): ObjectTaxPayment {
            $this->em->lock($accrual, LockMode::PESSIMISTIC_WRITE);
            $payment = $this->prepare($accrual, $input, $actor);
            $this->em->persist($payment);
            $this->em->flush();

            $this->calendar->completeForChange(
                CalendarScope::Accountant,
                NotificationKind::ObjectTaxPayment->code(),
                'object-tax-accrual',
                $accrual->id,
                $actor,
                $accrual->paymentDueDate,
                fn (): bool => !$this->hasOutstandingBalance($accrual, $this->today()),
            );

            return $payment;
        });
    }

    public function delete(ObjectTaxAccrual $accrual, int $paymentId): void
    {
        $payment = $this->em->getRepository(ObjectTaxPayment::class)->findOneBy([
            'id' => $paymentId,
            'objectTaxAccrual' => $accrual,
            'isDeleted' => false,
        ]) ?? throw new NotFoundHttpException('Оплата не найдена.');

        $payment->markDeleted();
        $this->em->flush();
    }

    public function prepare(ObjectTaxAccrual $accrual, ObjectTaxPaymentInput $input, User $actor): ObjectTaxPayment
    {
        $date = new \DateTimeImmutable($input->paymentDate);
        if ($date > $this->today()) {
            throw new InputException('paymentDate', 'Дата оплаты не может быть в будущем.');
        }
        if (bccomp($input->paymentSum, '0', 2) <= 0) {
            throw new InputException('paymentSum', 'Сумма оплаты должна быть больше нуля.');
        }

        return new ObjectTaxPayment($accrual, $date, $input->paymentSum, $actor, $this->clock->now());
    }

    public function hasOutstandingBalance(ObjectTaxAccrual $accrual, \DateTimeImmutable $today): bool
    {
        $payments = $this->byAccrual([$accrual])[$accrual->id] ?? [];

        return '0.00' !== $this->balance($accrual, $payments, $today)->outstandingAmount;
    }

    /** @param list<ObjectTaxPayment> $payments */
    public function balance(ObjectTaxAccrual $accrual, array $payments, \DateTimeImmutable $today): ObjectTaxBalance
    {
        $paid = '0.00';
        $paidByDeadline = '0.00';
        foreach ($payments as $payment) {
            if ($payment->paymentDate <= $today) {
                $paid = bcadd($paid, $payment->paymentSum, 2);
            }
            if ($payment->paymentDate <= $accrual->paymentDueDate) {
                $paidByDeadline = bcadd($paidByDeadline, $payment->paymentSum, 2);
            }
        }

        return new ObjectTaxBalance(
            $paid,
            $this->remaining($accrual->amount, $paid),
            $today >= $accrual->paymentDueDate ? $this->remaining($accrual->amount, $paidByDeadline) : null,
        );
    }

    public function status(ObjectTaxAccrual $accrual, ObjectTaxBalance $balance, \DateTimeImmutable $today): string
    {
        return match (true) {
            '0.00' === $balance->outstandingAmount => in_array($balance->outstandingAtDeadline, [null, '0.00'], true) ? 'paid' : 'paidLate',
            $today >= $accrual->paymentDueDate => 'overdue',
            default => 'awaitingPayment',
        };
    }

    public function today(): \DateTimeImmutable
    {
        $date = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d');

        return new \DateTimeImmutable($date);
    }

    private function remaining(string $amount, string $paid): string
    {
        return bccomp($amount, $paid, 2) > 0 ? bcsub($amount, $paid, 2) : '0.00';
    }
}
