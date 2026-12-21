<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class UnityProviderContractMeterInput
{
    public function __construct(
        #[Assert\Positive]
        public int $meterId = 0,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Date]
        public ?string $nextVerificationDate = null,
    ) {
    }
}
