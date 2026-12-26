<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ObjectTaxInput
{
    public function __construct(
        public bool $active,
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $validFrom,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Date]
        public ?string $validUntil = null,
        #[Assert\Positive(message: 'Выберите получателя платежа.')]
        public int $contractorId = 0,
        #[Assert\Positive]
        public ?int $taxId = null,
    ) {
    }
}
