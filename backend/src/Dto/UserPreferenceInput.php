<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class UserPreferenceInput
{
    public function __construct(
        #[Assert\NotNull]
        public mixed $value = null,
    ) {
    }
}
