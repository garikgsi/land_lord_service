<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ContractAccrualCorrectionInput
{
    public function __construct(
        #[Assert\Choice(choices: ['discount', 'restore', 'manual'])]
        public string $type,
        #[Assert\NotBlank]
        #[Assert\Regex('/^[0-9]+(?:\.[0-9]+)?$/D', message: 'Введите корректную сумму начисления.')]
        public string $amount,
        #[Assert\NotBlank]
        #[Assert\Regex('/^[0-9]+(?:\.[0-9]+)?$/D')]
        public string $expectedAmount,
        #[Assert\Positive]
        public ?int $expectedCorrectionId = null,
    ) {
    }
}
