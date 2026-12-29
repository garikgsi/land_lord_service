<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class ObjectTaxFileNameInput
{
    public function __construct(public string $name)
    {
    }
}
