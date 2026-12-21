<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ObjectUtilityTable;
use PHPUnit\Framework\TestCase;

final class ObjectUtilityTableTest extends TestCase
{
    private const WATER = ['id' => 1, 'name' => 'Water'];
    private const HEAT = ['id' => 2, 'name' => 'Heat'];
    private const SUPPLIER = ['id' => 3, 'name' => 'Supplier'];
    private const PROVIDER = ['id' => 10, 'unityProvider' => self::SUPPLIER, 'unity' => self::WATER];

    public function testAssociationRemainsVisibleWithoutAnObjectMeterAssignedToIt(): void
    {
        $rows = ObjectUtilityTable::assemble([self::PROVIDER], [
            ['id' => 1, 'installation' => ['type' => 'space', 'provider' => self::PROVIDER]],
            ['id' => 2, 'installation' => ['type' => 'object', 'provider' => null]],
            ['id' => 3, 'installation' => null],
        ], []);

        self::assertSame(['provider-10'], array_column($rows, 'id'));
        self::assertSame(10, $rows[0]['objectUnityProviderId']);
        self::assertSame([], $rows[0]['meters']);
    }

    public function testEveryContractAndUnassignedMeterKeepsItsOwnRow(): void
    {
        $rows = ObjectUtilityTable::assemble([self::PROVIDER], [
            ['id' => 1, 'installation' => ['type' => 'object', 'provider' => self::PROVIDER]],
            ['id' => 2, 'installation' => ['type' => 'object', 'provider' => self::PROVIDER]],
            ['id' => 3, 'installation' => ['type' => 'object', 'provider' => self::PROVIDER]],
        ], [
            ['id' => 5, 'meters' => [['id' => 1], ['id' => 2]], 'unityProvider' => self::SUPPLIER, 'unities' => [self::WATER], 'status' => 'active'],
            ['id' => 4, 'meters' => [], 'unityProvider' => self::SUPPLIER, 'unities' => [self::WATER], 'status' => 'finished'],
        ]);

        self::assertSame([
            ['provider-10-contract-5', 'active', [1, 2]], ['provider-10-contract-4', 'finished', []], ['provider-10-unassigned', null, [3]],
        ], array_map(static fn (array $row): array => [$row['id'], $row['contract']['status'] ?? null, array_column($row['meters'], 'id')], $rows));
    }

    public function testAContractAppearsUnderEachCommunicationAndDoesNotHideOtherSuppliers(): void
    {
        $otherProvider = ['id' => 11, 'unityProvider' => ['id' => 7, 'name' => 'Other'], 'unity' => self::WATER];
        $rows = ObjectUtilityTable::assemble([self::PROVIDER, $otherProvider], [], [
            ['id' => 8, 'meters' => [], 'unityProvider' => self::SUPPLIER, 'unities' => [self::WATER, self::HEAT]],
        ]);

        self::assertSame([[1, 3, 8], [1, 7, null], [2, 3, 8]], array_map(
            static fn (array $row): array => [$row['unity']['id'], $row['unityProvider']['id'], $row['contract']['id'] ?? null],
            $rows,
        ));
    }

    public function testOnlyDeletedContractsHideAnEmptySupplierRow(): void
    {
        $heat = ['id' => 11, 'unityProvider' => self::SUPPLIER, 'unity' => self::HEAT];
        $deleted = ['id' => 9, 'meters' => [], 'unityProvider' => self::SUPPLIER, 'unities' => [self::WATER], 'isDeleted' => true];

        $rows = ObjectUtilityTable::assemble([self::PROVIDER, $heat], [], [$deleted]);

        self::assertSame(['provider-11', 'provider-10-contract-9'], array_column($rows, 'id'));

        $working = ObjectUtilityTable::assemble([self::PROVIDER, $heat], [], [$deleted], showDeleted: false);

        self::assertSame(['provider-11'], array_column($working, 'id'));
    }

    public function testDeletedContractsDoNotChangeTheWorkingRows(): void
    {
        $meters = [
            ['id' => 1, 'installation' => ['type' => 'object', 'provider' => self::PROVIDER]],
        ];
        $deleted = ['id' => 9, 'meters' => [['id' => 1]], 'unityProvider' => self::SUPPLIER, 'unities' => [self::WATER], 'isDeleted' => true];
        $rows = ObjectUtilityTable::assemble([self::PROVIDER], $meters, [$deleted]);

        self::assertSame(['provider-10', 'provider-10-contract-9'], array_column($rows, 'id'));
        self::assertNull($rows[0]['contract']);
        self::assertSame($meters, $rows[0]['meters']);
        self::assertSame($deleted, $rows[1]['contract']);
        self::assertSame($meters, $rows[1]['meters']);
    }

    public function testAContractWithoutCommunicationsOrAssociationRemainsVisible(): void
    {
        $rows = ObjectUtilityTable::assemble([], [], [
            ['id' => 12, 'meters' => [], 'unityProvider' => self::SUPPLIER, 'unities' => []],
        ]);

        self::assertSame([null, 3, 12], [$rows[0]['unity'], $rows[0]['unityProvider']['id'], $rows[0]['contract']['id']]);
        self::assertNull($rows[0]['objectUnityProviderId']);
    }
}
