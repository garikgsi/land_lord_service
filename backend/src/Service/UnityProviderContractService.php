<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Dto\MeterInstallationInput;
use App\Dto\ObjectUnityProviderInput;
use App\Dto\UnityProviderContractInput;
use App\Dto\UnityProviderContractListQuery;
use App\Entity\EntityColor;
use App\Entity\LandLord;
use App\Entity\Meter;
use App\Entity\ObjectMeter;
use App\Entity\RentalObject;
use App\Entity\Unity;
use App\Entity\UnityProvider;
use App\Entity\UnityProviderContract;
use App\Entity\User;
use App\Exception\InputException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class UnityProviderContractService
{
    public function __construct(
        private EntityManagerInterface $em,
        private MeterService $meters,
        private MeterInstallationService $installations,
        private ObjectUnityProviderService $providers,
        private EntityColorService $colors,
        private RoleCalendarService $calendar,
    ) {
    }

    public function present(UnityProviderContract $contract): array
    {
        return $this->presentWithColor($contract, $this->colors->color($contract->getObject()->getLandLord()));
    }

    private function presentWithColor(UnityProviderContract $contract, ?string $objectColor): array
    {
        $unities = $contract->getUnities()->toArray();
        $meter = $contract->getMeter();
        $installed = null === $meter || $meter->isDeleted() ? null : $this->meters->present($meter);
        if (null !== $installed && ('object' !== ($installed['installation']['type'] ?? null) || $installed['installation']['object']['id'] !== $contract->getObject()->getId() || ($installed['installation']['provider']['unityProvider']['id'] ?? null) !== $contract->getUnityProvider()->getId())) {
            $installed = null;
        }
        $status = null !== $contract->getExpiryDate() && $contract->getExpiryDate() < new \DateTimeImmutable('today') ? 'finished' : ($contract->isSuspended() ? 'suspended' : 'active');

        return [...($contract->isDeleted() ? ['isDeleted' => true] : []),
            'id' => $contract->getId(), 'contractNum' => $contract->getContractNum(),
            'contractDate' => $contract->getContractDate()?->format('Y-m-d'), 'expiryDate' => $contract->getExpiryDate()?->format('Y-m-d'),
            'isSuspended' => $contract->isSuspended(), 'status' => $status,
            'object' => ['id' => $contract->getObject()->getId(), 'name' => $contract->getObject()->getName(), 'color' => $objectColor],
            'unityProvider' => ['id' => $contract->getUnityProvider()->getId(), 'name' => $contract->getUnityProvider()->getName()],
            'unities' => array_map(static fn (Unity $unity): array => ['id' => $unity->getId(), 'name' => $unity->getName()], $unities),
            'meterId' => $installed['id'] ?? null,
            'meters' => null === $installed ? [] : [$installed],
        ];
    }

    public function list(UnityProviderContractListQuery $input, ?int $objectId = null, bool $paginate = true): array
    {
        $query = $this->em->getRepository(UnityProviderContract::class)->createQueryBuilder('c', showDeleted: $input->showDeleted)
            ->join('c.object', 'o')->join('c.unityProvider', 'p')->addSelect('o', 'p');
        if (null !== $objectId) {
            $query->andWhere('o.id = :object')->setParameter('object', $objectId);
        }
        if (null !== $input->unityProviderId) {
            $query->andWhere('p.id = :provider')->setParameter('provider', $input->unityProviderId);
        }
        if (null !== $input->unityId) {
            $query->andWhere('c.unities IS EMPTY OR :unity MEMBER OF c.unities')->setParameter('unity', $input->unityId);
        }
        if ('all' !== $input->status) {
            $query->andWhere('finished' === $input->status ? 'c.expiryDate < :today' : '(c.expiryDate IS NULL OR c.expiryDate >= :today)')
                ->setParameter('today', new \DateTimeImmutable('today'));
            if ('finished' !== $input->status) {
                $query->andWhere('c.isSuspended = :suspended')->setParameter('suspended', 'suspended' === $input->status);
            }
        }
        if ($input->withMeters) {
            $query->andWhere('c.meter IS NOT NULL')->andWhere('EXISTS (SELECT om.id FROM '.ObjectMeter::class.' om JOIN om.meter selected JOIN om.objectUnityProvider op WHERE om.meter = c.meter AND om.object = c.object AND op.unityProvider = c.unityProvider AND selected.isDeleted = false)');
        }
        if ('' !== trim($input->query)) {
            $query->andWhere('LOWER(o.name) LIKE :query OR LOWER(p.name) LIKE :query OR LOWER(c.contractNum) LIKE :query')->setParameter('query', '%'.mb_strtolower(trim($input->query)).'%');
        }
        $total = (int) (clone $query)->select('COUNT(c.id)')->getQuery()->getSingleScalarResult();
        if (in_array(ltrim($input->sort ?? '', '-'), ['status', 'meters', 'unities', 'communicationLabel'], true)) {
            $query->leftJoin('c.meter', 'linkedMeter');
            if ('status' === ltrim($input->sort ?? '', '-')) {
                $query->setParameter('sortToday', new \DateTimeImmutable('today'));
            }
        }
        ListSort::apply($query, $input->sort, [
            'object' => 'LOWER(o.name)', 'unityProvider' => 'LOWER(p.name)', 'contractNum' => 'LOWER(c.contractNum)',
            'expiryLabel' => 'c.expiryDate',
            'status' => 'CASE WHEN c.expiryDate < :sortToday THEN 2 WHEN c.isSuspended = true THEN 1 ELSE 0 END',
            'communicationLabel' => '(SELECT MIN(communication.name) FROM App\Entity\Unity communication WHERE communication MEMBER OF c.unities)',
            'meters' => 'LOWER(linkedMeter.serialNumber)', 'unities' => 'linkedMeter.nextVerificationDate',
        ]);
        $query->leftJoin(EntityColor::class, 'ec', 'WITH', 'ec.entityType = :ownerType AND ec.entityId = IDENTITY(o.landLord)')
            ->addSelect('ec.color AS objectColor')->setParameter('ownerType', LandLord::colorType())
            ->addOrderBy('o.name', 'ASC')->addOrderBy('o.id', 'ASC')->addOrderBy('c.expiryDate', 'ASC')->addOrderBy('c.id', 'DESC');
        if ($paginate) {
            $query->setFirstResult(($input->page - 1) * 20)->setMaxResults(20);
        }
        $records = $query->getQuery()->getResult();

        return ['items' => array_map(fn (array $row): array => $this->presentWithColor($row[0], $row['objectColor']), $records), 'total' => $total, 'page' => $input->page, 'pageSize' => 20];
    }

    public function save(UnityProviderContractInput $input, ?UnityProviderContract $contract = null, ?User $actor = null): UnityProviderContract
    {
        $object = $this->em->getRepository(RentalObject::class)->find($input->objectId) ?? throw new InputException('objectId', 'Объект не найден.');
        $provider = $this->em->getRepository(UnityProvider::class)->find($input->unityProviderId) ?? throw new InputException('unityProviderId', 'Поставщик не найден.');
        if (1 !== count($input->unityIds)) {
            throw new InputException('unityIds', 'Выберите одну коммуникацию.');
        }
        $unities = [];
        foreach (array_unique($input->unityIds) as $id) {
            $unities[] = $this->em->getRepository(Unity::class)->find($id) ?? throw new InputException('unityIds', 'Коммуникация не найдена.');
        }

        return $this->em->wrapInTransaction(function () use ($input, $contract, $object, $provider, $unities, $actor): UnityProviderContract {
            $this->em->refresh($object, LockMode::PESSIMISTIC_WRITE);
            if (null !== $contract) {
                $this->em->refresh($contract, LockMode::PESSIMISTIC_WRITE);
            }
            $expiry = null === $input->expiryDate ? null : new \DateTimeImmutable($input->expiryDate);
            $oldExpiry = $contract?->getExpiryDate();
            $renewed = null !== $oldExpiry && (null === $expiry || $expiry > $oldExpiry)
                && $contract->getObject()->getId() === $object->getId() && $contract->getUnityProvider()->getId() === $provider->getId();
            $record = $contract ?? new UnityProviderContract($object, $provider, $expiry);
            $meter = null === $input->meterId ? null : ($this->em->getRepository(Meter::class)->find($input->meterId) ?? throw new InputException('meterId', 'Счётчик не найден.'));
            if (null !== $meter) {
                $this->em->refresh($meter, LockMode::PESSIMISTIC_WRITE);
                if ($meter->getUtility()->getId() !== $unities[0]->getId()) {
                    throw new InputException('meterId', 'Выберите счётчик указанной коммуникации.');
                }
                if (null !== $this->installations->present($meter) && $record->getMeter()?->getId() !== $meter->getId()) {
                    throw new InputException('meterId', 'Счётчик уже установлен. Выберите свободный прибор.');
                }
            }
            $previous = $record->getMeter();
            if (null !== $previous && $previous !== $meter) {
                $this->installations->save($previous, new MeterInstallationInput());
            }
            $link = $this->providers->add($object, new ObjectUnityProviderInput($provider->getId(), $unities[0]->getId()));
            if (null !== $meter) {
                $this->installations->save($meter, new MeterInstallationInput(objectId: $object->getId(), objectUnityProviderId: $link->getId(), nextVerificationDate: $input->nextVerificationDate));
            }
            $record->configure($object, $provider, $expiry, null === $input->contractNum ? null : (trim($input->contractNum) ?: null), null === $input->contractDate || '' === trim($input->contractDate) ? null : new \DateTimeImmutable($input->contractDate), $input->isSuspended, $unities);
            $record->setMeter($meter);
            $this->em->persist($record);
            $this->em->flush();
            if ($renewed) {
                $this->calendar->completeForChange(CalendarScope::Lawyer, 'supplier_contract.expiry', 'supplier-contract', $record->getId(), $actor, $oldExpiry);
            }

            return $record;
        });
    }

    public function remove(UnityProviderContract $record): void
    {
        $this->em->wrapInTransaction(function () use ($record): void {
            $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
            $record->markDeleted();
            $this->em->flush();
        });
    }
}
