<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\MeterInput;
use App\Dto\MeterInstallationInput;
use App\Dto\MeterListQuery;
use App\Dto\MeterVerificationDeadlineQuery;
use App\Entity\Meter;
use App\Entity\ObjectMeter;
use App\Entity\SpaceMeter;
use App\Exception\InputException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final readonly class MeterService
{
    public function __construct(
        private EntityManagerInterface $em,
        private UnityService $unities,
        private MeterInstallationService $installations,
        private MeterVerificationService $verifications,
        private MeterReadingService $readings,
        private MeterScheduleService $schedule,
        private UnityProviderContractMeterService $contracts,
    ) {
    }

    public function present(Meter $meter): array
    {
        $installation = $this->installations->present($meter);

        return [...($meter->isDeleted() ? ['isDeleted' => true] : []),
            'id' => $meter->getId(), 'name' => $this->name($meter),
            'utility' => $this->unities->present($meter->getUtility()),
            'model' => $meter->getModel(), 'comment' => $meter->getComment(),
            'createDate' => $meter->getCreateDate()->format('Y-m-d'), 'startRead' => $meter->getStartRead(),
            'serialNumber' => $meter->getSerialNumber(),
            'verificationDate' => $meter->getVerificationDate()?->format('Y-m-d'), 'readingDay' => $meter->getReadingDay(),
            'installation' => $installation, 'lastReading' => $this->readings->latest($meter),
            ...$this->verifications->state($meter), ...$this->schedule->state($meter, $installation),
        ];
    }

    public function list(MeterListQuery $input, bool $paginate = true): array
    {
        $query = $this->registryQuery($input->showDeleted);
        $this->filterObject($query, $input->objectId);

        if (null !== $input->spaceId) {
            $query->andWhere('s.id = :space AND s.isDeleted = false')->setParameter('space', $input->spaceId);
        }

        if (null !== $input->utilityId) {
            $query->andWhere('u.id = :utility')->setParameter('utility', $input->utilityId);
        }

        if ($input->objectOnly) {
            $query->andWhere('om.id IS NOT NULL AND o.isDeleted = false');
        }

        if ('installed' === $input->state) {
            $this->filterInstalled($query);
        } elseif ('uninstalled' === $input->state) {
            $query->andWhere('(om.id IS NULL OR o.isDeleted = true) AND (sm.id IS NULL OR s.isDeleted = true OR so.isDeleted = true)');
        }

        if ('' !== trim($input->query)) {
            $query->andWhere('LOWER(u.name) LIKE :query OR LOWER(m.serialNumber) LIKE :query OR LOWER(o.name) LIKE :query OR LOWER(s.name) LIKE :query OR LOWER(so.name) LIKE :query')
                ->setParameter('query', '%'.mb_strtolower(trim($input->query)).'%');
        }

        $total = (int) (clone $query)->select('COUNT(m.id)')->getQuery()->getSingleScalarResult();
        ListSort::apply($query, $input->sort, ['name' => "LOWER(CONCAT(u.name, ' ', COALESCE(m.serialNumber, '')))",
            'utility' => 'LOWER(u.name)', 'serialNumber' => 'LOWER(m.serialNumber)',
            'installation' => 'LOWER(COALESCE(o.name, so.name))',
            'verificationLabel' => 'm.nextVerificationDate', 'nextVerificationDate' => 'm.nextVerificationDate',
            'readingDueDate' => 'COALESCE(m.readingDay, o.readingDay, so.readingDay)',
            'lastReading' => '(SELECT MAX(mr.meterRead) FROM App\Entity\MeterReading mr WHERE mr.meter = m)',
            'readingLabel' => '(SELECT MAX(mr.meterRead) FROM App\Entity\MeterReading mr WHERE mr.meter = m)']);
        $query->addOrderBy('m.id', 'DESC');
        if ($paginate) {
            $query->setFirstResult(($input->page - 1) * $input->pageSize)->setMaxResults($input->pageSize);
        }
        $items = $query->getQuery()->getResult();

        return ['items' => array_map($this->present(...), $items), 'total' => $total, 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    public function verificationDeadlines(MeterVerificationDeadlineQuery $input): array
    {
        $today = new \DateTimeImmutable('today');
        $query = $this->verificationDeadlineQuery($input->objectId);

        if ($input->overdueOnly) {
            $query->andWhere('m.nextVerificationDate < :today')->setParameter('today', $today, Types::DATE_IMMUTABLE);
        }

        $total = (int) (clone $query)->select('COUNT(m.id)')->getQuery()->getSingleScalarResult();
        ListSort::apply($query, $input->sort, [
            'name' => "LOWER(CONCAT(u.name, ' ', COALESCE(m.serialNumber, '')))",
            'objectName' => 'LOWER(COALESCE(o.name, so.name))',
            'nextVerificationDate' => 'm.nextVerificationDate',
        ]);
        $rows = $query
            ->addSelect('o.name AS objectName', 'so.name AS spaceObjectName', 's.name AS spaceName')
            ->addOrderBy('m.id', 'DESC')
            ->setFirstResult(($input->page - 1) * $input->pageSize)
            ->setMaxResults($input->pageSize)
            ->getQuery()->getResult();

        $items = array_map(function (array $row) use ($today): array {
            $meter = $row[0];

            return [
                'id' => $meter->getId(),
                'name' => $this->name($meter),
                'objectName' => $row['objectName'] ?? $row['spaceObjectName'],
                'spaceName' => $row['spaceName'],
                'verificationDate' => $meter->getVerificationDate()?->format('Y-m-d'),
                ...$this->verifications->state($meter, $today),
            ];
        }, $rows);

        return ['items' => $items, 'total' => $total, 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    public function verificationDeadlineSummary(?int $objectId): array
    {
        $today = new \DateTimeImmutable('today');
        $query = $this->verificationDeadlineQuery($objectId)
            ->setParameter('today', $today, Types::DATE_IMMUTABLE);
        $utilities = (clone $query)
            ->select(
                'u.id AS id', 'u.name AS name', 'COUNT(m.id) AS installedCount',
                'SUM(CASE WHEN m.nextVerificationDate < :today THEN 1 ELSE 0 END) AS overdueCount',
            )
            ->groupBy('u.id, u.name')
            ->orderBy('u.name', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->getQuery()->getArrayResult();
        $next = (clone $query)
            ->select('m.nextVerificationDate AS date', 'COALESCE(o.name, so.name) AS objectName', 'u.name AS utilityName')
            ->andWhere('m.nextVerificationDate >= :today')
            ->orderBy('m.nextVerificationDate', 'ASC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return [
            'installed' => (int) array_sum(array_column($utilities, 'installedCount')),
            'overdue' => (int) array_sum(array_column($utilities, 'overdueCount')),
            'nextDate' => ($next['date'] ?? null)?->format('Y-m-d'),
            'nextObjectName' => $next['objectName'] ?? null,
            'nextUtilityName' => $next['utilityName'] ?? null,
            'installedByUtility' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'name' => $row['name'], 'count' => (int) $row['installedCount'],
            ], $utilities),
            'months' => $this->verificationMonths($query, $today),
        ];
    }

    /** @return list<array{month: string, count: int}> */
    private function verificationMonths(QueryBuilder $query, \DateTimeImmutable $today): array
    {
        $start = $today->modify('first day of this month');
        $end = $start->modify('+6 months');
        $rows = $query
            ->select('m.nextVerificationDate AS deadline', 'COUNT(m.id) AS meterCount')
            ->andWhere('m.nextVerificationDate >= :today AND m.nextVerificationDate < :end')
            ->setParameter('end', $end, Types::DATE_IMMUTABLE)
            ->groupBy('m.nextVerificationDate')
            ->getQuery()->getArrayResult();

        $months = [];
        for ($month = $start; $month < $end; $month = $month->modify('+1 month')) {
            $months[$month->format('Y-m-d')] = 0;
        }

        foreach ($rows as $row) {
            $months[$row['deadline']->format('Y-m-01')] += (int) $row['meterCount'];
        }

        return array_map(
            static fn (string $month, int $count): array => ['month' => $month, 'count' => $count],
            array_keys($months),
            array_values($months),
        );
    }

    private function verificationDeadlineQuery(?int $objectId): QueryBuilder
    {
        $query = $this->registryQuery();
        $this->filterInstalled($query);
        $this->filterObject($query, $objectId);

        return $query;
    }

    private function registryQuery(bool $showDeleted = false): QueryBuilder
    {
        return $this->em->getRepository(Meter::class)->createQueryBuilder('m', showDeleted: $showDeleted)
            ->join('m.utility', 'u')->addSelect('u')
            ->leftJoin(ObjectMeter::class, 'om', 'WITH', 'om.meter = m')->leftJoin('om.object', 'o')
            ->leftJoin(SpaceMeter::class, 'sm', 'WITH', 'sm.meter = m')->leftJoin('sm.space', 's')->leftJoin('s.object', 'so');
    }

    private function filterInstalled(QueryBuilder $query): void
    {
        $query->andWhere('(om.id IS NOT NULL AND o.isDeleted = false) OR (sm.id IS NOT NULL AND s.isDeleted = false AND so.isDeleted = false)');
    }

    private function filterObject(QueryBuilder $query, ?int $objectId): void
    {
        if (null !== $objectId) {
            $query->andWhere('(o.id = :object AND o.isDeleted = false) OR (so.id = :object AND s.isDeleted = false AND so.isDeleted = false)')->setParameter('object', $objectId);
        }
    }

    private function name(Meter $meter): string
    {
        return $meter->getUtility()->getName().' · '.($meter->getSerialNumber() ?? '#'.$meter->getId());
    }

    public function save(MeterInput $input, ?Meter $meter = null): Meter
    {
        $utility = $this->unities->find($input->utilityId) ?? throw new InputException('utilityId', 'Коммуникация не найдена.');

        if ((null === $meter || $meter->getUtility()->getId() !== $utility->getId()) && !$utility->getUseMeter()) {
            throw new InputException('utilityId', 'Для этой коммуникации установка счётчиков не предусмотрена.');
        }

        if (null !== $input->objectId && null !== $input->spaceId) {
            throw new InputException('objectId', 'Прибор можно установить только на объекте или в помещении.');
        }

        return $this->em->wrapInTransaction(function () use ($input, $meter, $utility): Meter {
            $new = null === $meter;

            if (!$new) {
                $this->em->refresh($meter, LockMode::PESSIMISTIC_WRITE);
            }

            $date = new \DateTimeImmutable($input->createDate);
            $first = $new ? false : $this->em->getConnection()->fetchAssociative('SELECT MIN(meter_read) AS value, MIN(meter_reading_date) AS date FROM meter_readings WHERE meter_id = ?', [$meter->getId()]);

            if (false !== $first && null !== $first['date'] && ($input->startRead > (int) $first['value'] || $date->format('Y-m-d') > substr($first['date'], 0, 10))) {
                throw new InputException('startRead', 'Дата производства и начальное показание должны предшествовать внесённым показаниям.');
            }

            if (!$new && false !== ($firstVerification = $this->em->getConnection()->fetchOne('SELECT MIN(verification_date) FROM meter_verifications WHERE meter_id = ?', [$meter->getId()])) && null !== $firstVerification && $date->format('Y-m-d') > $firstVerification) {
                throw new InputException('createDate', 'Дата производства не может быть позже проведённых поверок.');
            }

            if (!$new && null !== ($provider = $this->installations->present($meter)['provider'] ?? null) && $provider['unity']['id'] !== $utility->getId()) {
                throw new InputException('utilityId', 'Сначала очистите привязку поставщика к счётчику перед сменой коммуникации.');
            }

            $next = new \DateTimeImmutable($input->nextVerificationDate);
            $verification = null === $input->verificationDate ? $meter?->getVerificationDate() : new \DateTimeImmutable($input->verificationDate);
            if ($next < $date || (null !== $verification && $next <= $verification)) {
                throw new InputException('nextVerificationDate', 'Проверьте срок следующей поверки относительно производства и последней поверки.');
            }
            $meter ??= new Meter($utility, $date, (int) $input->startRead, $next);
            $meter->setUtility($utility);
            $meter->setModel(null === $input->model || '' === trim($input->model) ? null : trim($input->model));
            $meter->setComment(null === $input->comment || '' === trim($input->comment) ? null : trim($input->comment));
            $meter->setCreateDate($date);
            $meter->setStartRead((int) $input->startRead);
            if (null === $meter->getVerificationDate() || $verification >= $meter->getVerificationDate()) {
                $meter->setNextVerificationDate($next);
            }
            $meter->setSerialNumber(null === $input->serialNumber || '' === trim($input->serialNumber) ? null : trim($input->serialNumber));
            $meter->setReadingDay(null === $input->readingDay ? null : (int) $input->readingDay);
            $this->em->persist($meter);
            $this->em->flush();

            if ($new) {
                $this->installations->save($meter, new MeterInstallationInput(objectId: $input->objectId, spaceId: $input->spaceId, objectUnityProviderId: $input->objectUnityProviderId));
            }

            if (null !== $input->verificationDate && $input->verificationDate !== $meter->getVerificationDate()?->format('Y-m-d')) {
                $this->verifications->add($meter, new \DateTimeImmutable($input->verificationDate), $next);
            }

            return $meter;
        });
    }

    public function remove(Meter $record): void
    {
        $this->em->wrapInTransaction(function () use ($record): void {
            $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
            $this->contracts->release($record);
            $record->markDeleted();
            $this->em->flush();
        });
    }
}
