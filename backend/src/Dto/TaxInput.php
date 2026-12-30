<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\ContractPaymentOrder;
use App\Entity\ContractPaymentPeriod;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class TaxInput
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name,
        public ContractPaymentPeriod $period,
        public ContractPaymentOrder $paymentOrder,
        #[Assert\Range(min: 1, max: 28, notInRangeMessage: 'Укажите число месяца от 1 до 28.')]
        public ?int $paymentDueDay = null,
        public bool $paymentDueLastDay = false,
    ) {
    }
}
