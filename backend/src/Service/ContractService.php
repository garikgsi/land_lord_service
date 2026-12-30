<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Dto\ContractAmendmentInput;
use App\Dto\ContractIndexationInput;
use App\Dto\ContractInput;
use App\Dto\ContractListQuery;
use App\Dto\ObjectContractListQuery;
use App\Dto\RegistryListQuery;
use App\Dto\SpaceInput;
use App\Entity\Contract;
use App\Entity\ContractPaymentOrder;
use App\Entity\ContractPaymentPeriod;
use App\Entity\ContractPaymentTerms;
use App\Entity\ContractUtilityPayment;
use App\Entity\RentalObject;
use App\Entity\Space;
use App\Entity\User;
use App\Event\ContractHistoryAction;
use App\Event\ContractHistoryEvent;
use App\Exception\InputException;
use App\Notification\ContractNotificationEvent;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class ContractService
{
    public function __construct(
        private EntityManagerInterface $em,
        private SpaceService $spaces,
        private RenterService $renters,
        private ContractTypeService $types,
        private LandLordService $landLords,
        private RentIndexationCalculator $numbers,
        private ContractAccrualService $accruals,
        private ContractInterventionService $interventions,
        private RoleCalendarService $calendar,
        private EventDispatcherInterface $events,
        #[Autowire('%kernel.secret%')]
        private string $signingSecret,
    ) {
    }

    public function hasUnfinishedForObject(RentalObject $object): bool
    {
        return (int) $this->em->getRepository(Contract::class)->createQueryBuilder('c')
            ->select('COUNT(c.id)')->join('c.space', 's')
            ->andWhere('s.object = :object AND c.expiryDate >= :today')
            ->andWhere('c.annulmentDate IS NULL OR c.annulmentDate >= :today')
            ->andWhere('c.annulmentDate IS NULL OR c.annulmentDate >= c.contractDate')
            ->setParameter('object', $object)->setParameter('today', new \DateTimeImmutable('today'))
            ->getQuery()->getSingleScalarResult() > 0;
    }

    public function effectiveEnd(Contract $record): \DateTimeImmutable
    {
        return $record->getEffectiveEnd();
    }

    public function canRecontract(Contract $record): bool
    {
        if ($record->isDeleted() || $this->effectiveEnd($record) < new \DateTimeImmutable('today') || $this->effectiveEnd($record) < $record->getContractDate()) {
            return false;
        }

        return !(bool) $this->em->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM contracts WHERE NOT is_deleted AND space_id = ? AND id <> ? AND contract_date >= ? AND LEAST(expiry_date, annulment_date) >= contract_date)',
            [$record->getSpace()->getId(), $record->getId(), $record->getContractDate()->format('Y-m-d')],
        );
    }

    public function hasSuccessorAfterEnd(Contract $record): bool
    {
        return (bool) $this->em->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM contracts WHERE NOT is_deleted AND space_id = ? AND contract_date > ? AND LEAST(expiry_date, annulment_date) >= contract_date)',
            [$record->getSpace()->getId(), $this->effectiveEnd($record)->format('Y-m-d')],
        );
    }

    public function present(Contract $record, bool $includeSecurityBalance = false): array
    {
        $end = $this->effectiveEnd($record);
        $today = new \DateTimeImmutable('today');
        $status = $end < $record->getContractDate() ? 'cancelled' : ($end < $today ? 'finished' : ($record->getContractDate() > $today ? 'upcoming' : 'active'));

        $space = $this->spaces->present($record->getSpace());
        if (!$record->getContractType()->usesArea()) {
            $space['square'] = '0';
        }

        return [...($record->isDeleted() ? ['isDeleted' => true] : []),
            'validFrom' => $record->getValidFrom()?->format('Y-m-d\TH:i:s.u\Z'),
            'isSigned' => $record->isSigned(),
            'hasHoliday' => null !== $record->getHolidayUntil(),
            'holidayUntil' => $record->getHolidayUntil()?->format('Y-m-d'),
            'indexationOnRenewal' => $record->isIndexationOnRenewal(),
            'utilityPayment' => $record->getUtilityPayment()->value,
            'paymentOrder' => $record->getPaymentOrder()->value,
            'paymentPeriod' => $record->getPaymentPeriod()->value,
            'paymentDueDay' => $record->getPaymentDueDay(),
            'paymentDueLastDay' => null === $record->getPaymentDueDay(),
            'paymentDueDate' => $this->accruals->contractPaymentDueDate($record)?->format('Y-m-d'),
            'id' => $record->getId(), 'contractNum' => $record->getContractNum(),
            'contractDate' => $record->getContractDate()->format('Y-m-d'), 'expiryDate' => $record->getExpiryDate()->format('Y-m-d'),
            'annulmentDate' => $record->getAnnulmentDate()?->format('Y-m-d'), 'effectiveEnd' => $end->format('Y-m-d'),
            'monthlyPayment' => $record->getMonthlyPayment(), 'securityPayment' => $record->getSecurityPayment(),
            ...($includeSecurityBalance ? [
                'securityBalance' => $this->accruals->securityBalanceAt($record),
                'walletBalance' => $this->accruals->walletBalance($record),
            ] : []),
            'lastIndexationDate' => $record->getLastIndexationDate()?->format('Y-m-d'),
            'increaseDate' => $record->getIncreaseDate()?->format('Y-m-d'), 'increasePercent' => $record->getIncreasePercent(),
            'increaseIntervalMonths' => $record->getIncreaseIntervalMonths(),
            'nextIndexationReminderDate' => $this->reminderDate($record, new \DateTimeImmutable('today'))?->format('Y-m-d'),
            'space' => $space,
            'renter' => $this->renters->present($record->getRenter()),
            'landLord' => $this->landLords->present($record->getLandLord()),
            'contractType' => $this->types->present($record->getContractType()),
            'status' => $status, 'canRecontract' => $this->canRecontract($record),
            'attentionDates' => $this->interventions->attentionDates($record->getId()),
        ];
    }

    public function list(ContractListQuery $input): array
    {
        $query = $this->em->getRepository(Contract::class)->createQueryBuilder('c', showDeleted: $input->showDeleted)
            ->addSelect('s', 'o', 'r', 't', 'l', 'w')->join('c.space', 's')->join('s.object', 'o')
            ->join('c.renter', 'r')->join('r.ownership', 'w')->join('c.contractType', 't')->join('c.landLord', 'l');
        if ('' !== trim($input->query)) {
            $query->andWhere('LOWER(c.contractNum) LIKE :query OR LOWER(r.name) LIKE :query OR LOWER(s.name) LIKE :query')
                ->setParameter('query', '%'.mb_strtolower(trim($input->query)).'%');
        }
        foreach (['objectId' => 'o.id', 'renterId' => 'r.id', 'spaceId' => 's.id'] as $field => $column) {
            if (null !== $input->$field) {
                $query->andWhere($column.' = :'.$field)->setParameter($field, $input->$field);
            }
        }
        $end = '(CASE WHEN c.annulmentDate IS NOT NULL AND c.annulmentDate < c.expiryDate THEN c.annulmentDate ELSE c.expiryDate END)';
        if (null !== $input->expiryFrom || null !== $input->expiryTo) {
            $query->andWhere($end.' >= c.contractDate');
        }
        if (null !== $input->expiryFrom) {
            $query->andWhere($end.' >= :from')->setParameter('from', $input->expiryFrom);
        }
        if (null !== $input->expiryTo) {
            $query->andWhere('c.contractDate <= :to')->setParameter('to', $input->expiryTo);
        }
        if ('all' !== $input->status) {
            $condition = match ($input->status) {
                'cancelled' => $end.' < c.contractDate',
                'finished' => $end.' >= c.contractDate AND '.$end.' < :today',
                'upcoming' => $end.' >= c.contractDate AND '.$end.' >= :today AND c.contractDate > :today',
                'active' => $end.' >= :today AND c.contractDate <= :today',
            };
            $query->andWhere($condition);
            if ('cancelled' !== $input->status) {
                $query->setParameter('today', new \DateTimeImmutable('today'));
            }
        }
        $total = (int) (clone $query)->select('COUNT(c.id)')->getQuery()->getSingleScalarResult();
        if ('status' === ltrim($input->sort ?? '', '-')) {
            $query->setParameter('today', new \DateTimeImmutable('today'));
        }
        ListSort::apply($query, $input->sort, [
            'contractNum' => 'LOWER(c.contractNum)', 'space' => "LOWER(CONCAT(o.name, ' ', s.name))",
            'renter' => 'LOWER(r.name)', 'period' => 'c.contractDate', 'payment' => 'c.monthlyPayment',
            'status' => 'CASE WHEN c.isSigned = false THEN 0 WHEN '.$end.' < c.contractDate THEN 1 WHEN '.$end.' < :today THEN 2 WHEN c.contractDate > :today THEN 3 ELSE 4 END',
        ]);
        $records = $query->addOrderBy('c.expiryDate', 'ASC')->addOrderBy('c.id', 'ASC')
            ->setFirstResult(($input->page - 1) * $input->pageSize)->setMaxResults($input->pageSize)->getQuery()->getResult();

        return ['items' => array_map($this->present(...), $records), 'total' => $total, 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    public function forObject(RentalObject $object, ObjectContractListQuery $input): array
    {
        $page = $this->interventions->contractPageForObject($object->getId(), $input);
        $items = [];
        if ([] !== $page['ids']) {
            $records = $this->em->getRepository(Contract::class)->createQueryBuilder('c')
                ->addSelect('s', 'o', 'r', 't', 'l', 'w')->join('c.space', 's')->join('s.object', 'o')
                ->join('c.renter', 'r')->join('r.ownership', 'w')->join('c.contractType', 't')->join('c.landLord', 'l')
                ->andWhere('c.id IN (:ids)')->setParameter('ids', $page['ids'])->getQuery()->getResult();
            foreach ($records as $record) {
                $items[$record->getId()] = $this->present($record);
            }
        }

        return ['items' => array_map(static fn (int $id): array => $items[$id], $page['ids']), 'total' => $page['total'], 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    public function legalList(RegistryListQuery $input): array
    {
        $query = $this->em->getRepository(Contract::class)->createQueryBuilder('c')
            ->addSelect('s', 'o', 'r', 't', 'l', 'w')->join('c.space', 's')->join('s.object', 'o')
            ->join('c.renter', 'r')->join('r.ownership', 'w')->join('c.contractType', 't')->join('c.landLord', 'l')
            ->andWhere('c.contractDate <= :today AND c.expiryDate >= :today AND (c.annulmentDate IS NULL OR c.annulmentDate >= :today)')
            ->setParameter('today', new \DateTimeImmutable('today'));
        $total = (int) (clone $query)->select('COUNT(c.id)')->getQuery()->getSingleScalarResult();
        ListSort::apply($query, $input->sort, [
            'objectLabel' => 'LOWER(o.name)', 'renterLabel' => 'LOWER(r.name)', 'squareLabel' => 's.square',
            'paymentLabel' => 'c.monthlyPayment', 'expiryLabel' => 'c.expiryDate', 'indexationLabel' => 'c.increaseDate',
            'percentLabel' => 'c.increasePercent', 'statusLabel' => 'c.isSigned',
        ]);
        $records = $query->addOrderBy('o.name', 'ASC')->addOrderBy('o.id', 'ASC')->addOrderBy('r.name', 'ASC')->addOrderBy('c.id', 'DESC')
            ->setFirstResult(($input->page - 1) * $input->pageSize)->setMaxResults($input->pageSize)->getQuery()->getResult();

        return ['items' => array_map($this->present(...), $records), 'total' => $total, 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    public function signingPreview(ContractInput $input, ?Contract $record = null): array
    {
        $type = $this->types->find($input->contractTypeId) ?? throw new InputException('contractTypeId', 'Тип договора не найден.');
        if ($type->usesArea()) {
            $this->validateSquare($input->square);
        }

        return $this->planSigning($input, $record, $type->usesArea());
    }

    private function planSigning(ContractInput $input, ?Contract $record, bool $usesArea): array
    {
        if (!$input->isSigned || $record?->isSigned()) {
            throw new InputException('isSigned', 'Расчёт доступен только при подписании неподписанного договора.');
        }
        $end = new \DateTimeImmutable($input->expiryDate);
        if (null !== $record?->getAnnulmentDate()) {
            $end = min($end, $record->getAnnulmentDate());
        }
        $plan = $this->accruals->plan(
            new \DateTimeImmutable($input->contractDate),
            $end,
            $input->monthlyPayment,
            $this->holidayUntil($input, $record),
            includeHolidayPeriods: null === $record,
            terms: $this->paymentTerms($input, $record),
        );
        $terms = (array) $input;
        unset($terms['signingConfirmation']);
        $terms['square'] = $usesArea ? $input->square : '0';
        $plan['confirmation'] = hash_hmac('sha256', json_encode([
            'contractId' => $record?->getId(),
            'validFrom' => $record?->getValidFrom()?->format('Y-m-d H:i:s.u'),
            'usesArea' => $usesArea,
            'terms' => $terms,
            'plan' => $plan,
        ], JSON_THROW_ON_ERROR), $this->signingSecret);

        return $plan;
    }

    private function paymentTerms(ContractInput|ContractAmendmentInput $input, ?Contract $record): ContractPaymentTerms
    {
        $current = $record?->getPaymentTerms() ?? new ContractPaymentTerms();
        $period = null === $input->paymentPeriod ? $current->period : ContractPaymentPeriod::from($input->paymentPeriod);
        if (null !== $record && $period !== $current->period) {
            throw new InputException('paymentPeriod', 'Периодичность сохранённого договора изменить нельзя.');
        }
        $order = null === $input->paymentOrder ? $current->order : ContractPaymentOrder::from($input->paymentOrder);
        $day = match ($input->paymentDueLastDay) {
            true => null,
            false => $input->paymentDueDay ?? throw new InputException('paymentDueDay', 'Укажите число месяца.'),
            null => $input->paymentDueDay ?? $current->day,
        };

        return new ContractPaymentTerms($order, $period, $day);
    }

    private function holidayUntil(ContractInput $input, ?Contract $record): ?\DateTimeImmutable
    {
        if (null !== $record) {
            $saved = $record->getHolidayUntil();
            if (null !== $input->hasHoliday && $input->holidayUntil !== $saved?->format('Y-m-d')) {
                throw new InputException('holidayUntil', 'Условия каникул зафиксированы при создании договора.');
            }

            return $saved;
        }

        if (!$input->hasHoliday) {
            return null;
        }

        if (null === $input->holidayUntil || $input->holidayUntil < $input->contractDate || $input->holidayUntil > $input->expiryDate) {
            throw new InputException('holidayUntil', 'Дата окончания каникул должна быть в пределах срока аренды.');
        }

        return new \DateTimeImmutable($input->holidayUntil);
    }

    public function save(ContractInput $input, User $actor, ?Contract $record = null): Contract
    {
        $object = $this->em->getRepository(RentalObject::class)->find($input->objectId) ?? throw new InputException('objectId', 'Объект не найден.');
        $renter = $this->renters->find($input->renterId) ?? throw new InputException('renterId', 'Арендатор не найден.');
        $type = $this->types->find($input->contractTypeId) ?? throw new InputException('contractTypeId', 'Тип договора не найден.');
        $previous = null === $input->previousContractId ? null : $this->em->getRepository(Contract::class)->find($input->previousContractId);
        if (null !== $input->previousContractId && null === $previous) {
            throw new InputException('previousContractId', 'Предыдущий договор не найден.');
        }
        $start = new \DateTimeImmutable($input->contractDate);
        $end = new \DateTimeImmutable($input->expiryDate);

        return $this->em->wrapInTransaction(function () use ($input, $record, $previous, $object, $renter, $type, $start, $end, $actor): Contract {
            $originalSpace = $record?->getSpace() ?? $previous?->getSpace();
            $sourceObject = $originalSpace?->getObject();
            $objects = [$object->getId() => $object];
            if (null !== $sourceObject) {
                $objects[$sourceObject->getId()] = $sourceObject;
            }
            ksort($objects);
            foreach ($objects as $lockedObject) {
                $this->em->refresh($lockedObject, LockMode::PESSIMISTIC_WRITE);
            }
            if (null !== $originalSpace) {
                $this->em->refresh($originalSpace, LockMode::PESSIMISTIC_WRITE);
                if ($originalSpace->getObject()->getId() !== $sourceObject->getId()) {
                    throw new ConflictHttpException('Помещение было перемещено другим пользователем. Обновите договор.');
                }
            }
            if (null !== $previous) {
                $this->em->refresh($previous, LockMode::PESSIMISTIC_WRITE);
                if ($previous->getSpace()->getId() !== $originalSpace->getId()) {
                    throw new ConflictHttpException('Помещение предыдущего договора изменилось. Обновите данные.');
                }
            }
            if (null !== $record) {
                $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
                if ($record->getSpace()->getId() !== $originalSpace->getId()) {
                    throw new ConflictHttpException('Помещение договора изменилось. Обновите договор.');
                }
                if ($record->isSigned() && !$input->isSigned) {
                    throw new ConflictHttpException('Подписание договора нельзя отменить.');
                }
            }
            SoftDeletionGuard::assertActive($this->em, $type);
            $usesArea = $type->usesArea();
            $wasSigned = $record?->isSigned() ?? false;
            $sourceUsesArea = ($record ?? $previous)?->getContractType()->usesArea();
            $areaModeChanged = null !== $sourceUsesArea && $sourceUsesArea !== $usesArea;
            if ($areaModeChanged && ($wasSigned || null !== $previous)) {
                throw new InputException('contractTypeId', 'Для смены режима учёта площади оформите отдельный договор.');
            }
            $space = $record?->getSpace() ?? $previous?->getSpace();
            $square = $usesArea ? $input->square : (null === $space || $areaModeChanged ? '0' : null);
            if ($usesArea) {
                if (null === $square && (null === $space || $areaModeChanged)) {
                    throw new InputException('square', 'Укажите площадь нового помещения.');
                }
                $this->validateSquare($square);
            }
            $oldEnd = $record?->getEffectiveEnd();
            $oldStart = $record?->getContractDate();
            $holidayUntil = $this->holidayUntil($input, $record);
            $sameSignedPeriod = $wasSigned && $start == $record->getContractDate() && $end == $record->getExpiryDate();
            $rateChanged = $wasSigned && !$this->numbers->same($record->getMonthlyPayment(), $input->monthlyPayment);
            $depositChanged = $wasSigned && !$this->numbers->same($record->getSecurityPayment(), $input->securityPayment);
            $rename = null !== $record && '' !== trim($input->spaceName) && trim($input->spaceName) !== $space->getName();
            if ($wasSigned && null !== $input->signingConfirmation) {
                throw new ConflictHttpException('Договор уже подписан. Обновите карточку перед изменением реквизитов.');
            }
            $signingPlan = $input->isSigned && !$wasSigned ? $this->planSigning($input, $record, $usesArea) : null;
            if (null !== $signingPlan && $signingPlan['monthCount'] > 0 && !hash_equals($signingPlan['confirmation'], $input->signingConfirmation ?? '')) {
                throw new InputException('signingConfirmation', 'Расчёт требует подтверждения. Проверьте сумму и подтвердите начисление.');
            }
            $version = $record?->getValidFrom();
            $resizing = false;
            if (null !== $space) {
                $objectChanged = $space->getObject()->getId() !== $object->getId();
                $squareChanged = null !== $square && !$this->numbers->same($square, $space->getSquare());
                if ($wasSigned && $objectChanged) {
                    throw new InputException('objectId', 'Объект подписанного договора не меняется. Оформите новый договор.');
                }
                if ($squareChanged && null === $record) {
                    throw new InputException('square', 'При перезаключении используется текущая площадь помещения.');
                }
                if ($wasSigned && $squareChanged) {
                    $this->spaces->resize($space, $square);
                    $resizing = true;
                } elseif (null !== $record && ($objectChanged || $squareChanged)) {
                    $this->validatePeriods($space, null, null, null, $record->getId());
                    $space = $this->spaces->reviseForDraft($space, $record->getId(), $object, $square ?? $space->getSquare(), $record->getRenter(), $renter);
                }
            }
            if (null === $record && null !== $previous) {
                if ($previous->getSpace()->getObject()->getId() !== $object->getId() || !$this->canRecontract($previous)) {
                    throw new InputException('previousContractId', 'Этот договор нельзя перезаключить на прежнем Space. После освобождения создайте новое помещение.');
                }
                if ($start != $this->effectiveEnd($previous)->modify('+1 day')) {
                    throw new InputException('contractDate', 'Новый договор должен начинаться на следующий день после окончания предыдущего, без перерыва.');
                }
            }
            if (null === $space) {
                $space = $this->spaces->create($object, $renter, $square, $input->spaceName);
            } elseif (null !== $space->getId()) {
                $this->validatePeriods($space, $start, $end, $record?->getAnnulmentDate(), $record?->getId());
            }
            if ($rename) {
                $this->spaces->rename($space, new SpaceInput($input->spaceName));
            }
            $saved = $record ?? new Contract($space, $renter, $object->getLandLord(), $type, $input->securityPayment, $end, $start, trim($input->contractNum), $input->monthlyPayment);
            $saved->setSpace($space);
            if (!$wasSigned) {
                $saved->setLandLord($object->getLandLord());
            }
            $saved->setSigned($input->isSigned);
            if (null !== $input->utilityPayment) {
                $saved->setUtilityPayment(ContractUtilityPayment::from($input->utilityPayment));
            }
            $saved->setHolidayUntil($holidayUntil);
            $previousPaymentTerms = $record?->getPaymentTerms();
            $paymentTerms = $this->paymentTerms($input, $record);
            $saved->setPaymentTerms($paymentTerms);
            $saved->setRenter($renter);
            $saved->setContractType($type);
            $saved->setContractNum(trim($input->contractNum));
            $saved->setContractDate($start);
            $saved->setExpiryDate($end);
            $saved->setMonthlyPayment($input->monthlyPayment);
            $saved->setSecurityPayment($input->securityPayment);
            if (null !== $input->indexationOnRenewal) {
                $saved->setIndexationOnRenewal($input->indexationOnRenewal);
            }
            $saved->setIncreaseDate($saved->isIndexationOnRenewal() || null === $input->increaseDate
                ? null
                : new \DateTimeImmutable($input->increaseDate));
            $saved->setIncreasePercent($input->increasePercent);
            if (null === $saved->getIncreaseDate()) {
                $saved->setIncreaseIntervalMonths(null);
            }
            $this->em->persist($saved);
            $this->em->flush();
            if ($usesArea && !$sameSignedPeriod) {
                $newContractId = null === $record && null === $previous ? $saved->getId() : null;
                $this->spaces->assertAvailable($object, $newContractId);
            }
            $this->recordVersion($saved, $version, $actor);
            if ($resizing && null !== ($spaceVersion = $space->getValidFrom())) {
                $this->events->dispatch(new ContractHistoryEvent(
                    $saved->getId(),
                    ContractHistoryAction::SpaceVersion,
                    $actor?->getId(),
                    occurredAt: $spaceVersion,
                    spaceId: $space->getId(),
                ));
            }
            if (null !== $signingPlan) {
                $this->accruals->chargeSecurityDeposit($saved, $actor);
                if (null !== $record && null !== $holidayUntil) {
                    $this->accruals->finalizeHolidayDueDates($saved);
                }
                $this->accruals->postPlannedAccruals($saved, $signingPlan['periods'], $actor);
            } elseif (null === $record && null !== $holidayUntil) {
                $periods = $this->accruals->holidayPeriods($start, $holidayUntil, $input->monthlyPayment, $saved->getPaymentPeriod());
                $this->accruals->postPlannedAccruals($saved, $periods, $actor);
            } elseif ($wasSigned && ($rateChanged || !$sameSignedPeriod)) {
                $this->accruals->recalculateRent($saved, $actor, $oldEnd, $rateChanged);
            }
            if ($depositChanged) {
                $this->accruals->recalculateDeposit($saved, $actor);
            }
            if ($wasSigned && $previousPaymentTerms != $paymentTerms) {
                $this->accruals->refreshOpenPaymentDeadlines($saved);
            }
            if (!$wasSigned && null !== $oldStart && ($saved->isSigned() || $oldStart != $start)) {
                $this->calendar->completeForChange(
                    CalendarScope::Lawyer,
                    ContractNotificationEvent::Signing->value,
                    'contract',
                    $saved->getId(),
                    $actor,
                    $oldStart,
                );
            }
            if (null !== $actor && !$wasSigned && $saved->isSigned()) {
                if (null !== $record) {
                    $this->calendar->completeForChange(CalendarScope::Lawyer, 'contract.unsigned', 'contract', $saved->getId(), $actor);
                }
                $this->completePreviousRenewal($saved, $previous, $actor, wasDraft: null !== $record);
            }
            if ($wasSigned && $saved->getEffectiveEnd() > $oldEnd) {
                $this->calendar->completeForChange(CalendarScope::Lawyer, 'contract.expiry', 'contract', $saved->getId(), $actor, $oldEnd);
            }

            return $saved;
        });
    }

    private function validateSquare(?string $square): void
    {
        if (null !== $square && !preg_match('/^(?=.*[1-9])[0-9]+(?:\.[0-9]+)?$/D', $square)) {
            throw new InputException('square', 'Введите положительную площадь.');
        }
    }

    private function completePreviousRenewal(Contract $signed, ?Contract $previous, User $actor, bool $wasDraft): void
    {
        $priorEnd = $signed->getContractDate()->modify('-1 day');
        $previousId = $previous?->getId();
        if (null === $previousId && $wasDraft) {
            // The existing draft used the same Space, but does not store previousContractId.
            $ids = $this->em->getConnection()->fetchFirstColumn(
                'SELECT id FROM contracts WHERE space_id = ? AND id <> ? AND NOT is_deleted
                   AND contract_date <= ? AND LEAST(expiry_date, annulment_date) = ? LIMIT 2',
                [$signed->getSpace()->getId(), $signed->getId(), $priorEnd->format('Y-m-d'), $priorEnd->format('Y-m-d')],
            );
            $previousId = 1 === count($ids) ? (int) $ids[0] : null;
        }
        if (null !== $previousId) {
            $this->calendar->completeForChange(CalendarScope::Lawyer, 'contract.expiry', 'contract', $previousId, $actor, $priorEnd);
        }
    }

    public function remove(Contract $record): void
    {
        $this->withLockedContract($record, function () use ($record): Contract {
            if ($record->isSigned()) {
                throw new ConflictHttpException('Подписанный договор удалять нельзя.');
            }
            $record->markDeleted();
            $this->em->flush();
            $this->spaces->removeIfUnused($record->getSpace());
            $this->em->flush();

            return $record;
        });
    }

    public function restore(Contract $record): void
    {
        $this->withLockedContract($record, function () use ($record): Contract {
            if (!$record->isDeleted()) {
                return $record;
            }
            $space = $record->getSpace();
            $object = $space->getObject();
            SoftDeletionGuard::assertActive($this->em, $object, $record->getLandLord(), $record->getRenter(), $record->getContractType());
            if ($object->getLandLord() !== $record->getLandLord()) {
                throw new ConflictHttpException('Арендодатель объекта изменился.');
            }
            $this->validatePeriods($space, $record->getContractDate(), $record->getExpiryDate(), $record->getAnnulmentDate(), $record->getId());
            $space->restore();
            $record->restore();
            $this->em->flush();

            return $record;
        });
    }

    public function amend(Contract $record, ContractAmendmentInput $input, ?User $actor = null): Contract
    {
        $renter = $this->renters->find($input->renterId) ?? throw new InputException('renterId', 'Арендатор не найден.');

        return $this->withLockedContract($record, function () use ($record, $input, $renter, $actor): Contract {
            $version = $record->getValidFrom();
            $oldEnd = $record->getEffectiveEnd();
            $end = new \DateTimeImmutable($input->expiryDate);
            if ($end < $record->getContractDate()) {
                throw new InputException('expiryDate', 'Окончание не может быть раньше начала аренды.');
            }
            $this->validatePeriods($record->getSpace(), $record->getContractDate(), $end, $record->getAnnulmentDate(), $record->getId());
            $rateChanged = !$this->numbers->same($record->getMonthlyPayment(), $input->monthlyPayment);
            $rentChanged = $end != $record->getExpiryDate() || $rateChanged;
            $record->setRenter($renter);
            $record->setExpiryDate($end);
            $record->setMonthlyPayment($input->monthlyPayment);
            $previousPaymentTerms = $record->getPaymentTerms();
            $paymentTerms = $this->paymentTerms($input, $record);
            $record->setPaymentTerms($paymentTerms);
            if (null !== $input->indexationOnRenewal && $input->indexationOnRenewal !== $record->isIndexationOnRenewal()) {
                if (!$input->indexationOnRenewal && null === $record->getIncreaseDate() && null !== $record->getIncreasePercent()) {
                    throw new InputException('indexationOnRenewal', 'Снимите отметку в карточке договора и укажите дату индексации либо очистите процент.');
                }
                $record->setIndexationOnRenewal($input->indexationOnRenewal);
                if ($input->indexationOnRenewal) {
                    $record->setIncreaseDate(null);
                    $record->setIncreaseIntervalMonths(null);
                }
            }
            $this->em->flush();
            $this->recordVersion($record, $version, $actor);
            if ($rentChanged) {
                $this->accruals->recalculateRent($record, $actor, $oldEnd, $rateChanged);
            }
            if ($record->isSigned() && $previousPaymentTerms != $paymentTerms) {
                $this->accruals->refreshOpenPaymentDeadlines($record);
            }
            if ($record->isSigned() && $record->getEffectiveEnd() > $oldEnd) {
                $this->calendar->completeForChange(CalendarScope::Lawyer, 'contract.expiry', 'contract', $record->getId(), $actor, $oldEnd);
            }

            return $record;
        });
    }

    public function index(Contract $record, ContractIndexationInput $input, ?User $actor = null): Contract
    {
        return $this->withLockedContract($record, function () use ($record, $input, $actor): Contract {
            $version = $record->getValidFrom();
            $date = new \DateTimeImmutable($input->increaseDate);
            if ($date < $record->getContractDate() || $date > $this->effectiveEnd($record)) {
                throw new InputException('increaseDate', 'Дата индексации должна входить в период аренды.');
            }
            $current = $record->getMonthlyPayment();
            if (!$this->numbers->same($current, $input->currentMonthlyPayment)) {
                throw new ConflictHttpException('Платёж за период изменился. Откройте индексацию заново.');
            }
            $amount = 'percent' === $input->calculationMode
                ? $this->numbers->amount($current, $input->increasePercent)
                : bcround($input->newMonthlyPayment, 2);
            $percent = 'percent' === $input->calculationMode
                ? $input->increasePercent : $this->numbers->percent($current, $amount);
            $record->setIncreaseDate($date);
            $record->setLastIndexationDate($date);
            $record->setIncreasePercent($percent);
            $record->setIncreaseIntervalMonths($input->periodic ? $input->intervalMonths : null);
            $record->setMonthlyPayment($amount);
            $this->em->flush();
            $this->recordVersion($record, $version, $actor);
            if (!$this->numbers->same($current, $amount)) {
                $this->accruals->recalculateRent($record, $actor);
            }
            $this->calendar->completeForChange(CalendarScope::Lawyer, 'contract.indexation', 'contract', $record->getId(), $actor, $date);

            return $record;
        });
    }

    public function annul(Contract $record, \DateTimeImmutable $date, ?User $actor = null): Contract
    {
        return $this->withLockedContract($record, function () use ($record, $date, $actor): Contract {
            $version = $record->getValidFrom();
            $this->validatePeriods($record->getSpace(), $record->getContractDate(), $record->getExpiryDate(), $date, $record->getId());
            $oldEnd = $record->getEffectiveEnd();
            $record->setAnnulmentDate($date);
            $this->em->flush();
            $this->recordVersion($record, $version, $actor);
            if ($oldEnd != $record->getEffectiveEnd()) {
                $this->accruals->recalculateRent($record, $actor, $oldEnd);
            }
            if ($record->getEffectiveEnd() == $date) {
                $this->calendar->completeForChange(CalendarScope::Lawyer, 'contract.termination', 'contract', $record->getId(), $actor, $date);
            }

            return $record;
        });
    }

    private function recordVersion(Contract $record, ?\DateTimeImmutable $previous, ?User $actor): void
    {
        $version = $record->getValidFrom();
        if ($record->isSigned() && null !== $version && $version != $previous) {
            $this->events->dispatch(new ContractHistoryEvent(
                $record->getId(),
                ContractHistoryAction::ContractVersion,
                $actor?->getId(),
                occurredAt: $version,
            ));
        }
    }

    public function calendar(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $records = $this->em->getRepository(Contract::class)->createQueryBuilder('c')
            ->addSelect('s', 'o', 'r')
            ->join('c.space', 's')->join('s.object', 'o')->join('c.renter', 'r')
            ->andWhere('c.contractDate < :end AND c.expiryDate >= :start')
            ->setParameter('start', $start)->setParameter('end', $end)->getQuery()->getResult();
        $events = [];
        foreach ($records as $record) {
            $effectiveEnd = $this->effectiveEnd($record);
            if ($effectiveEnd < $record->getContractDate()) {
                continue;
            }
            $url = '/contracts/'.$record->getId();
            $number = 'Договор № '.$record->getContractNum();
            $links = $this->calendarLinks($record);
            if ($effectiveEnd >= $start && $effectiveEnd < $end) {
                $terminated = null !== $record->getAnnulmentDate() && $record->getAnnulmentDate() == $effectiveEnd;
                $category = $terminated ? 'contract-termination' : 'contract-renewal';
                $events[] = [
                    'id' => 'end-'.$record->getId(), 'title' => 'Окончание договора № '.$record->getContractNum(), 'summary' => $number,
                    'start' => $effectiveEnd->format('Y-m-d'), 'allDay' => true, 'url' => $url, 'color' => '#d63939',
                    'category' => $category,
                    'calendarLabel' => $this->calendarActionLabel($record, $category),
                    'description' => $terminated ? 'Дата расторжения договора аренды.' : 'Истекает срок действия договора аренды.',
                    'links' => $links,
                ];
            }
            $reminder = $this->reminderDate($record, $start);
            while (null !== $reminder && $reminder < $end) {
                $events[] = [
                    'id' => 'reminder-'.$record->getId().'-'.$reminder->format('Ymd'),
                    'title' => 'Напоминание об индексации № '.$record->getContractNum(), 'summary' => $number,
                    'start' => $reminder->format('Y-m-d'), 'allDay' => true, 'url' => $url, 'color' => '#f76707',
                    'category' => 'contract-indexation', 'description' => 'Наступает срок плановой индексации аренды.',
                    'calendarLabel' => $this->calendarActionLabel($record, 'contract-indexation'),
                    'links' => $links,
                ];
                $reminder = $this->reminderDate($record, $reminder->modify('+1 day'));
            }
        }

        return $events;
    }

    public function calendarActionLabel(Contract $record, string $category): array
    {
        $action = match ($category) {
            'contract-renewal' => 'Продлить договор ',
            'contract-termination' => 'Расторжение договора ',
            'contract-indexation' => 'Индексация договора ',
        };

        return ['text' => $action.$record->getRenter()->getName()];
    }

    public function calendarLinks(Contract $record): array
    {
        $space = $record->getSpace();
        $object = $space->getObject();
        $renter = $record->getRenter();

        return [
            ['path' => '/contracts/'.$record->getId(), 'label' => 'Договор № '.$record->getContractNum()],
            ['path' => '/renters/'.$renter->getId(), 'label' => $renter->getName()],
            ['path' => '/objects/'.$object->getId(), 'label' => $object->getName()],
            ['path' => '/spaces/'.$space->getId(), 'label' => $space->getName()],
        ];
    }

    public function reminderDate(Contract $record, \DateTimeImmutable $from): ?\DateTimeImmutable
    {
        $anchor = $record->getIncreaseDate();
        $months = $record->getIncreaseIntervalMonths();
        if (null === $anchor || null === $months) {
            return null;
        }
        $distance = ((int) $from->format('Y') - (int) $anchor->format('Y')) * 12 + (int) $from->format('n') - (int) $anchor->format('n');
        $occurrence = max(1, intdiv(max(0, $distance), $months));
        do {
            $first = $anchor->modify('first day of this month')->modify('+'.($months * $occurrence).' months');
            $day = min((int) $anchor->format('j'), (int) $first->format('t'));
            $date = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day);
            ++$occurrence;
        } while ($date < $from);

        return $date <= $this->effectiveEnd($record) && $date >= $record->getContractDate() ? $date : null;
    }

    private function withLockedContract(Contract $record, callable $action): Contract
    {
        return $this->em->wrapInTransaction(function () use ($record, $action): Contract {
            $space = $record->getSpace();
            $object = $space->getObject();
            $this->em->refresh($object, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($space, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
            if ($record->getSpace()->getId() !== $space->getId() || $space->getObject()->getId() !== $object->getId()) {
                throw new ConflictHttpException('Помещение договора изменилось. Обновите договор.');
            }
            $result = $action();
            if ($record->getContractType()->usesArea()) {
                $this->spaces->assertAvailable($object);
            }

            return $result;
        });
    }

    private function validatePeriods(Space $space, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end, ?\DateTimeImmutable $annulment, ?int $exceptId): void
    {
        $periods = [];
        foreach ($this->em->getRepository(Contract::class)->findBy(['space' => $space]) as $other) {
            if ($other->getId() === $exceptId || $this->effectiveEnd($other) < $other->getContractDate()) {
                continue;
            }
            $periods[] = [$other->getContractDate(), $this->effectiveEnd($other)];
        }
        $effective = null !== $annulment && $annulment < $end ? $annulment : $end;
        if (null !== $start && null !== $effective && $effective >= $start) {
            $periods[] = [$start, $effective];
        }
        usort($periods, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        for ($index = 1; $index < count($periods); ++$index) {
            if ($periods[$index][0] <= $periods[$index - 1][1]) {
                throw new ConflictHttpException('Периоды договоров одного помещения пересекаются. Дата окончания включена в аренду.');
            }
            if ($periods[$index][0] != $periods[$index - 1][1]->modify('+1 day')) {
                throw new ConflictHttpException('Изменение создаёт перерыв между договорами одного Space. После освобождения нужен новый Space.');
            }
        }
    }
}
