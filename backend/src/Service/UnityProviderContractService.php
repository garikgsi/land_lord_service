<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Dto\MeterInstallationInput;
use App\Dto\ObjectUnityProviderInput;
use App\Dto\UnityProviderContractInput;
use App\Dto\UnityProviderContractMeterInput;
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
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class UnityProviderContractService
{
    public function __construct(
        private EntityManagerInterface $em,
        private MeterService $meters,
        private MeterInstallationService $installations,
        private ObjectUnityProviderService $providers,
        private UnityService $unities,
        private EntityColorService $colors,
        private RoleCalendarService $calendar,
    ) {
    }

    public function findForDisplay(int $id): UnityProviderContract
    {
        $record = $this->em->find(UnityProviderContract::class, $id);
        $contract = $record?->getMergedInto() ?? $record;
        if (null === $contract || $contract->isDeleted()) {
            throw new NotFoundHttpException('Договор не найден.');
        }

        return $contract;
    }

    public function present(UnityProviderContract $contract): array
    {
        return $this->presentWithColor($contract, $this->colors->color($contract->getObject()->getLandLord()));
    }

    private function presentWithColor(UnityProviderContract $contract, ?string $objectColor): array
    {
        $unities = $contract->getUnities()->toArray();
        $installed = [];
        foreach ($contract->getMeters() as $meter) {
            if (!$meter->isDeleted()) {
                $view = $this->meters->present($meter);
                if ($this->matchesInstallation($contract, $view['installation'])) {
                    $installed[] = $view;
                }
            }
        }
        usort($installed, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        $status = null !== $contract->getExpiryDate() && $contract->getExpiryDate() < new \DateTimeImmutable('today') ? 'finished' : ($contract->isSuspended() ? 'suspended' : 'active');

        return [...($contract->isDeleted() ? ['isDeleted' => true] : []),
            'id' => $contract->getId(), 'contractNum' => $contract->getContractNum(),
            'contractDate' => $contract->getContractDate()?->format('Y-m-d'), 'expiryDate' => $contract->getExpiryDate()?->format('Y-m-d'),
            'isSuspended' => $contract->isSuspended(), 'status' => $status,
            'object' => ['id' => $contract->getObject()->getId(), 'name' => $contract->getObject()->getName(), 'color' => $objectColor],
            'unityProvider' => ['id' => $contract->getUnityProvider()->getId(), 'name' => $contract->getUnityProvider()->getName()],
            'unities' => array_map($this->unities->present(...), $unities),
            'meterId' => $installed[0]['id'] ?? null,
            'meters' => $installed,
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
            $installed = 'SELECT om.id FROM '.ObjectMeter::class.' om JOIN om.meter selected JOIN om.objectUnityProvider op'
                .' WHERE selected MEMBER OF c.meters AND om.object = c.object AND op.unityProvider = c.unityProvider AND selected.isDeleted = false';
            if (null !== $input->unityId) {
                $installed .= ' AND IDENTITY(selected.utility) = :unity';
            }
            $query->andWhere('EXISTS ('.$installed.')');
        }
        if ('' !== trim($input->query)) {
            $query->andWhere('LOWER(o.name) LIKE :query OR LOWER(p.name) LIKE :query OR LOWER(c.contractNum) LIKE :query')->setParameter('query', '%'.mb_strtolower(trim($input->query)).'%');
        }
        $total = (int) (clone $query)->select('COUNT(c.id)')->getQuery()->getSingleScalarResult();
        if ('status' === ltrim($input->sort ?? '', '-')) {
            $query->setParameter('sortToday', new \DateTimeImmutable('today'));
        }
        ListSort::apply($query, $input->sort, [
            'object' => 'LOWER(o.name)', 'unityProvider' => 'LOWER(p.name)', 'contractNum' => 'LOWER(c.contractNum)',
            'expiryLabel' => 'c.expiryDate',
            'status' => 'CASE WHEN c.expiryDate < :sortToday THEN 2 WHEN c.isSuspended = true THEN 1 ELSE 0 END',
            'communicationLabel' => '(SELECT MIN(communication.name) FROM App\Entity\Unity communication WHERE communication MEMBER OF c.unities)',
            'meters' => '(SELECT MIN(LOWER(linked.serialNumber)) FROM '.Meter::class.' linked WHERE linked MEMBER OF c.meters)',
            'unities' => '(SELECT MIN(verification.nextVerificationDate) FROM '.Meter::class.' verification WHERE verification MEMBER OF c.meters)',
        ]);
        $query->leftJoin(EntityColor::class, 'ec', 'WITH', 'ec.entityType = :ownerType AND ec.entityId = IDENTITY(o.landLord)')
            ->addSelect('ec.color AS objectColor')->setParameter('ownerType', LandLord::colorType())
            ->addOrderBy('o.name', 'ASC')->addOrderBy('o.id', 'ASC')->addOrderBy('c.expiryDate', 'ASC')->addOrderBy('c.id', 'DESC');
        if ($paginate) {
            $query->setFirstResult(($input->page - 1) * $input->pageSize)->setMaxResults($input->pageSize);
        }
        $records = $query->getQuery()->getResult();

        return ['items' => array_map(fn (array $row): array => $this->presentWithColor($row[0], $row['objectColor']), $records), 'total' => $total, 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    public function save(
        UnityProviderContractInput $input,
        ?UnityProviderContract $contract = null,
        ?User $actor = null,
        bool $legacyMeterField = false,
        bool $canInstall = false,
    ): UnityProviderContract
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

        return $this->em->wrapInTransaction(function () use ($input, $contract, $object, $provider, $unities, $actor, $legacyMeterField, $canInstall): UnityProviderContract {
            $this->em->refresh($object, LockMode::PESSIMISTIC_WRITE);
            $selected = null === $input->meterId ? null : $this->findMeter($input->meterId);
            $lockedMeters = $contract?->getMeters()->toArray() ?? [];
            if (null !== $selected) {
                $lockedMeters[] = $selected;
            }
            usort($lockedMeters, static fn (Meter $a, Meter $b): int => $a->getId() <=> $b->getId());
            foreach ($lockedMeters as $meter) {
                $this->em->refresh($meter, LockMode::PESSIMISTIC_WRITE);
            }
            if (null !== $contract) {
                $this->lockActive($contract);
            }

            $expiry = null === $input->expiryDate ? null : new \DateTimeImmutable($input->expiryDate);
            $oldExpiry = $contract?->getExpiryDate();
            $renewed = null !== $oldExpiry && (null === $expiry || $expiry > $oldExpiry)
                && $contract->getObject()->getId() === $object->getId() && $contract->getUnityProvider()->getId() === $provider->getId();
            $record = $contract ?? new UnityProviderContract($object, $provider, $expiry);
            $current = $record->getMeters()->toArray();
            $contextChanged = $record->getObject() !== $object || $record->getUnityProvider() !== $provider
                || ($contract && !$record->getUnities()->contains($unities[0]));
            $attachmentChanged = $legacyMeterField && $selected !== (reset($current) ?: null);
            if (!$canInstall && ($attachmentChanged || ($contextChanged && [] !== $current))) {
                throw new AccessDeniedHttpException();
            }
            if ($attachmentChanged && count($current) > 1) {
                throw new InputException('meterId', 'Измените привязки на вкладке «Счетчики».');
            }
            $target = $attachmentChanged ? (null === $selected ? [] : [$selected]) : $current;
            foreach ($target as $meter) {
                if ($meter->getUtility() !== $unities[0]) {
                    throw $attachmentChanged
                        ? new InputException('meterId', 'Выберите счётчик указанной коммуникации.')
                        : new InputException('unityIds', 'Снимите счётчики другой коммуникации перед изменением договора.');
                }
            }
            $link = $this->providers->add($object, new ObjectUnityProviderInput($provider->getId(), $unities[0]->getId()));
            if ($attachmentChanged && [] !== $current) {
                $this->detach($record, reset($current));
            }
            if ($attachmentChanged || $contextChanged) {
                foreach ($target as $meter) {
                    $this->installations->save($meter, new MeterInstallationInput(
                        objectId: $object->getId(),
                        objectUnityProviderId: $link->getId(),
                        requireUninstalled: !in_array($meter, $current, true),
                    ));
                    $record->addMeter($meter);
                }
            }
            $record->configure($object, $provider, $expiry, null === $input->contractNum ? null : (trim($input->contractNum) ?: null), null === $input->contractDate || '' === trim($input->contractDate) ? null : new \DateTimeImmutable($input->contractDate), $input->isSuspended, $unities);
            $this->em->persist($record);
            $this->em->flush();
            if ($renewed) {
                $this->calendar->completeForChange(CalendarScope::Lawyer, 'supplier_contract.expiry', 'supplier-contract', $record->getId(), $actor, $oldExpiry);
            }

            return $record;
        });
    }

    public function attachMeter(UnityProviderContract $contract, UnityProviderContractMeterInput $input): UnityProviderContract
    {
        $meter = $this->findMeter($input->meterId);

        return $this->em->wrapInTransaction(function () use ($contract, $input, $meter): UnityProviderContract {
            $object = $contract->getObject();
            $this->em->refresh($object, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($meter, LockMode::PESSIMISTIC_WRITE);
            $this->lockActive($contract);
            if ($contract->getObject() !== $object) {
                throw new ConflictHttpException('Объект договора изменился. Обновите карточку договора.');
            }
            if ($contract->getMeters()->contains($meter)) {
                return $contract;
            }

            $unity = $meter->getUtility();
            if ($meter->isDeleted() || !$unity->getUseMeter() || !$contract->getUnities()->contains($unity)) {
                throw new InputException('meterId', 'Выберите счётчик коммуникации договора.');
            }
            $link = $this->providers->add($contract->getObject(), new ObjectUnityProviderInput($contract->getUnityProvider()->getId(), $unity->getId()));
            $this->installations->save($meter, new MeterInstallationInput(
                objectId: $contract->getObject()->getId(),
                objectUnityProviderId: $link->getId(),
                requireUninstalled: true,
            ));
            $contract->addMeter($meter);

            return $contract;
        });
    }

    public function detachMeter(UnityProviderContract $contract, Meter $meter): UnityProviderContract
    {
        return $this->em->wrapInTransaction(function () use ($contract, $meter): UnityProviderContract {
            $this->em->refresh($meter, LockMode::PESSIMISTIC_WRITE);
            $this->lockActive($contract);
            if ($contract->getMeters()->contains($meter)) {
                $this->detach($contract, $meter);
            }

            return $contract;
        });
    }

    private function detach(UnityProviderContract $contract, Meter $meter): void
    {
        if ($this->matchesInstallation($contract, $this->installations->present($meter))) {
            $this->installations->save($meter, new MeterInstallationInput());
        }
        $contract->removeMeter($meter);
    }

    private function matchesInstallation(UnityProviderContract $contract, ?array $installation): bool
    {
        return 'object' === ($installation['type'] ?? null)
            && $installation['object']['id'] === $contract->getObject()->getId()
            && ($installation['provider']['unityProvider']['id'] ?? null) === $contract->getUnityProvider()->getId();
    }

    private function findMeter(int $id): Meter
    {
        return $this->em->getRepository(Meter::class)->find($id) ?? throw new InputException('meterId', 'Счётчик не найден.');
    }

    private function lockActive(UnityProviderContract $contract): void
    {
        $this->em->refresh($contract, LockMode::PESSIMISTIC_WRITE);
        if ($contract->isDeleted()) {
            throw new NotFoundHttpException('Договор не найден.');
        }
    }

    public function remove(UnityProviderContract $record): void
    {
        $this->em->wrapInTransaction(function () use ($record): void {
            // Meter assignment locks meters before the contract.
            $lockedMeters = $record->getMeters()->toArray();
            usort($lockedMeters, static fn (Meter $a, Meter $b): int => $a->getId() <=> $b->getId());
            foreach ($lockedMeters as $meter) {
                $this->em->refresh($meter, LockMode::PESSIMISTIC_WRITE);
            }
            $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
            if ($record->isDeleted()) {
                return;
            }

            foreach ($record->getMeters()->toArray() as $meter) {
                if (!in_array($meter, $lockedMeters, true)) {
                    throw new ConflictHttpException('Список счётчиков договора изменился. Обновите страницу и повторите удаление.');
                }
                $this->detach($record, $meter);
            }
            $record->markDeleted();
        });
    }
}
