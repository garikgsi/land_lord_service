<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class PersonalCalendarEventInput
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $title = '',
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $date = '',
        public ?string $description = null,
        #[Assert\Regex(pattern: '/^#[0-9a-f]{6}$/iD', message: 'Выберите цвет в формате #RRGGBB.')]
        public ?string $color = null,
        #[Assert\Positive]
        public ?int $responsibleId = null,
    ) {
    }
}
