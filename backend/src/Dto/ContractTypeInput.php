<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ContractTypeInput
{
    public function __construct(
        #[Assert\NotBlank(message: 'Укажите наименование.', normalizer: 'trim')]
        public string $name = '',
        public ?bool $usesArea = null,
    ) {
    }
}
