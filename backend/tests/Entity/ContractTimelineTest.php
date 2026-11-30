<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Service\ContractTimeline;
use PHPUnit\Framework\TestCase;

final class ContractTimelineTest extends TestCase
{
    public function testOnlyAreaChangesDuringContractLifetimeSplitItsVersions(): void
    {
        $contracts = [
            ['valid_from' => '2026-10-01', 'valid_to' => '2026-11-01', 'contract_num' => 'A'],
            ['valid_from' => '2026-11-01', 'valid_to' => null, 'contract_num' => 'B'],
        ];
        $spaces = [
            ['valid_from' => null, 'square' => '90'],
            ['valid_from' => '2026-09-01', 'square' => '80'],
            ['valid_from' => '2026-10-05', 'square' => '80.0'],
            ['valid_from' => '2026-10-20', 'square' => '65.5'],
            ['valid_from' => '2026-11-01', 'square' => '70'],
        ];

        self::assertSame([
            ['valid_from' => '2026-10-01', 'valid_to' => '2026-10-20', 'contract_num' => 'A', 'square' => '80'],
            ['valid_from' => '2026-10-20', 'valid_to' => '2026-11-01', 'contract_num' => 'A', 'square' => '65.5'],
            ['valid_from' => '2026-11-01', 'valid_to' => null, 'contract_num' => 'B', 'square' => '70'],
        ], ContractTimeline::withArea($contracts, $spaces));
    }
}
