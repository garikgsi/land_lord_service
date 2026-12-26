<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ObjectTaxAccrualInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $periodStart,
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $paymentDueDate,
        #[Assert\NotBlank]
        #[Assert\Regex('/^[0-9]{1,16}(?:\.[0-9]{1,2})?$/D', message: 'Укажите сумму в рублях с точностью до копеек.')]
        public string $amount,
        #[Assert\Valid]
        public ?ObjectTaxPaymentInput $payment = null,
    ) {
    }
}
