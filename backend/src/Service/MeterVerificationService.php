<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Entity\Meter;
use App\Entity\MeterVerification;
use App\Entity\User;
use App\Exception\InputException;
use App\Notification\NotificationKind;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MeterVerificationService
{
    public function __construct(private EntityManagerInterface $em, private RoleCalendarService $calendar)
    {
    }

    public function state(Meter $meter, ?\DateTimeImmutable $today = null): array
    {
        $due = $meter->getNextVerificationDate();

        return ['nextVerificationDate' => $due->format('Y-m-d'), 'verificationExpired' => $due < ($today ?? new \DateTimeImmutable('today'))];
    }

    public function list(Meter $meter, ?string $sort = null): array
    {
        $query = $this->em->getRepository(MeterVerification::class)->createQueryBuilder('v')->andWhere('v.meter = :meter')->setParameter('meter', $meter);
        ListSort::apply($query, $sort, ['date' => 'v.verificationDate', 'nextVerification' => 'v.nextVerificationDate']);
        $items = array_map($this->present(...), $query->addOrderBy('v.verificationDate', 'DESC')->addOrderBy('v.id', 'DESC')->getQuery()->getResult());

        return ['items' => $items, 'total' => count($items), 'page' => 1, 'pageSize' => count($items)];
    }

    public function present(MeterVerification $record): array
    {
        return ['id' => $record->getId(), 'meterId' => $record->getMeter()->getId(), 'verificationDate' => $record->getVerificationDate()->format('Y-m-d'), 'nextVerificationDate' => $record->getNextVerificationDate()?->format('Y-m-d')];
    }

    public function add(Meter $meter, \DateTimeImmutable $date, \DateTimeImmutable $next, ?User $actor = null): MeterVerification
    {
        return $this->em->wrapInTransaction(function () use ($meter, $date, $next, $actor): MeterVerification {
            $this->em->refresh($meter, LockMode::PESSIMISTIC_WRITE);
            if ($next <= $date) {
                throw new InputException('nextVerificationDate', 'Следующая поверка должна быть позже текущей.');
            }
            if ($date < $meter->getCreateDate()) {
                throw new InputException('verificationDate', 'Поверка не может быть раньше даты производства.');
            }
            if ($date > new \DateTimeImmutable('today')) {
                throw new InputException('verificationDate', 'Дата поверки не может быть в будущем.');
            }

            $record = $this->em->getRepository(MeterVerification::class)->findOneBy(['meter' => $meter, 'verificationDate' => $date])
                ?? new MeterVerification($meter, $date, $next);
            $record->setNextVerificationDate($next);
            $oldDue = $meter->getNextVerificationDate();
            $previous = $meter->getVerificationDate();
            if (null === $previous || $date >= $previous) {
                $meter->setVerificationDate($date);
                $meter->setNextVerificationDate($next);
            }
            $this->em->persist($record);
            $this->em->flush();
            if ((null === $previous || $date > $previous) && $next != $oldDue) {
                $this->calendar->completeForChange(CalendarScope::Technician, NotificationKind::MeterVerification->code(), 'meter', $meter->getId(), $actor, $oldDue);
            }

            return $record;
        });
    }
}
