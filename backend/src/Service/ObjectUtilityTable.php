<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\MeterListQuery;
use App\Dto\ObjectUnityProviderListQuery;
use App\Dto\ObjectUtilityTableQuery;
use App\Dto\UnityProviderContractListQuery;
use App\Entity\RentalObject;
use App\Notification\NotificationKind;

final readonly class ObjectUtilityTable
{
    public function __construct(
        private ObjectUnityProviderService $providers,
        private MeterService $meters,
        private UnityProviderContractService $contracts,
        private NotificationTypeService $notificationTypes,
    ) {
    }

    public function list(RentalObject $object, ObjectUtilityTableQuery $input): array
    {
        $associations = $this->providers->list($object, new ObjectUnityProviderListQuery())['items'];
        $meters = $this->meters->list(new MeterListQuery(objectId: $object->getId(), state: 'installed', objectOnly: true), paginate: false)['items'];
        $contracts = $this->contracts->list(new UnityProviderContractListQuery(showDeleted: true), $object->getId(), paginate: false)['items'];
        $rows = self::assemble($associations, $meters, $contracts, showDeleted: $input->showDeleted);
        $rows = array_values(array_filter(
            $rows,
            static fn (array $row): bool => (null === $input->unityProviderId || $row['unityProvider']['id'] === $input->unityProviderId)
            && (null === $input->unityId || ($row['unity']['id'] ?? null) === $input->unityId)
            && ('all' === $input->status || ($row['contract']['status'] ?? null) === $input->status)
            && (!$input->withMeters || [] !== $row['meters'])
        ));

        ListSort::rows($rows, $input->sort, [
            'unity' => static fn (array $row) => $row['unity']['name'] ?? null,
            'unityProvider' => static fn (array $row) => $row['unityProvider']['name'],
            'contractNumLabel' => static fn (array $row) => $row['contract']['contractNum'] ?? null,
            'expiryLabel' => static fn (array $row) => $row['contract']['expiryDate'] ?? null,
            'statusLabel' => static fn (array $row) => $row['contract']['status'] ?? null,
            'meters' => static fn (array $row) => [] === $row['meters'] ? null : implode(', ', array_column($row['meters'], 'name')),
        ]);

        $warning = $this->notificationTypes->configuration(NotificationKind::SupplierContractExpiry);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow'));
        $todayDate = $today->format('Y-m-d');
        $throughDate = $warning?->isActive() ? $today->modify('+'.$warning->getDays().' days')->format('Y-m-d') : null;
        $items = array_map(static function (array $row) use ($todayDate, $throughDate): array {
            $expiry = $row['contract']['expiryDate'] ?? null;
            $row['expiryAttention'] = null !== $expiry && null !== $throughDate && $expiry >= $todayDate && $expiry <= $throughDate;

            return $row;
        }, array_slice($rows, ($input->page - 1) * $input->pageSize, $input->pageSize));

        return ['items' => $items, 'total' => count($rows), 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    public static function assemble(array $associations, array $meters, array $contracts, bool $showDeleted = true): array
    {
        $deleted = array_filter($contracts, static fn (array $contract): bool => $contract['isDeleted'] ?? false);
        $active = array_diff_key($contracts, $deleted);
        $rows = self::assembleContracts($associations, $meters, $active);

        if ([] !== $deleted) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => null !== $row['contract']
                || [] !== $row['meters']
                || !array_any($deleted, static fn (array $contract): bool => self::matchesGroup($contract, $row))));

            if ($showDeleted) {
                $deletedRows = self::assembleContracts($associations, $meters, $deleted);
                array_push($rows, ...array_filter($deletedRows, static fn (array $row): bool => null !== $row['contract']));
            }
        }

        return $rows;
    }

    private static function assembleContracts(array $associations, array $meters, array $contracts): array
    {
        $groups = [];
        foreach ($associations as $association) {
            $groups['provider-'.$association['id']] = [
                'id' => 'provider-'.$association['id'], 'objectUnityProviderId' => $association['id'], 'unity' => $association['unity'],
                'unityProvider' => $association['unityProvider'], 'meters' => [],
            ];
        }
        foreach ($meters as $meter) {
            $installation = $meter['installation'];
            $key = 'provider-'.($installation['provider']['id'] ?? '');
            if ('object' === ($installation['type'] ?? null) && isset($groups[$key])) {
                $groups[$key]['meters'][] = $meter;
            }
        }

        foreach ($contracts as $contract) {
            foreach ($contract['unities'] ?: [null] as $unity) {
                $provider = $contract['unityProvider'];
                if (array_any(
                    $groups,
                    static fn (array $group): bool => $group['unityProvider']['id'] === $provider['id'] && (null === $unity || ($group['unity']['id'] ?? null) === $unity['id'])
                )) {
                    continue;
                }

                $key = 'contract-provider-'.$provider['id'].'-unity-'.($unity['id'] ?? 'none');
                $groups[$key] = ['id' => $key, 'objectUnityProviderId' => null, 'unity' => $unity, 'unityProvider' => $provider, 'meters' => []];
            }
        }

        $rows = [];
        foreach ($groups as $group) {
            $matching = array_filter(
                $contracts,
                static fn (array $contract): bool => self::matchesGroup($contract, $group)
            );
            if ([] === $matching) {
                $rows[] = [...$group, 'contract' => null];
                continue;
            }

            $assigned = [];
            foreach ($matching as $contract) {
                $ids = array_fill_keys(array_column($contract['meters'], 'id'), true);
                $assigned += $ids;
                $rows[] = [
                    ...$group, 'id' => $group['id'].'-contract-'.$contract['id'], 'contract' => $contract,
                    'meters' => array_values(array_filter($group['meters'], static fn (array $meter): bool => isset($ids[$meter['id']]))),
                ];
            }

            $unassigned = array_values(array_filter($group['meters'], static fn (array $meter): bool => !isset($assigned[$meter['id']])));
            if ([] !== $unassigned) {
                $rows[] = [...$group, 'id' => $group['id'].'-unassigned', 'contract' => null, 'meters' => $unassigned];
            }
        }

        return $rows;
    }

    private static function matchesGroup(array $contract, array $group): bool
    {
        return $contract['unityProvider']['id'] === $group['unityProvider']['id']
            && ([] === $contract['unities'] || in_array($group['unity']['id'] ?? null, array_column($contract['unities'], 'id'), true));
    }
}
