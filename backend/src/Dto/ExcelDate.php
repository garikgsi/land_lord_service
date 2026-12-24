<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class ExcelDate
{
    public function __construct(
        public string|\DateTimeInterface $value,
        public ?string $displayFormat = null,
    ) {
    }
}
