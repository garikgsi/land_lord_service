<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class ExcelSheet
{
    /**
     * @param list<string>                                             $headers
     * @param iterable<list<string|\DateTimeInterface|ExcelDate|null>> $rows
     * @param list<string>                                             $moneyHeaders
     * @param array<string, string>                                    $dateFormats
     */
    public function __construct(
        public string $name,
        public array $headers,
        public iterable $rows,
        public array $moneyHeaders = [],
        public array $dateFormats = [],
    ) {
    }
}
