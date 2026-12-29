<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ContractAccrualCreateInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Date]
        #[Assert\Regex('/-01$/D', message: 'Укажите первое число месяца начисления.')]
        public string $periodMonth,
        #[Assert\Choice(choices: ['rent', 'utility', 'both'], message: 'Выберите вид начисления.')]
        public ?string $type = null,
    ) {
    }
}
