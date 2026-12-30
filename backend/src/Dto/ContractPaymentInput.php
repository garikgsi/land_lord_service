<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ContractPaymentInput
{
    public function __construct(
        public bool $full = false,
        #[Assert\Date]
        public ?string $paymentDate = null,
        #[Assert\Regex('/^[0-9]+(?:\.[0-9]+)?$/D', message: 'Введите корректную сумму оплаты.')]
        public ?string $amount = null,
        #[Assert\Regex('/^[0-9]+(?:\.[0-9]+)?$/D', message: 'Повторите полную сумму оплаты.')]
        public ?string $confirmedAmount = null,
    ) {
    }
}
