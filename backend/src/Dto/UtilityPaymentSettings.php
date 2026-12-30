<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\ContractPaymentOrder;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UtilityPaymentSettings
{
    public function __construct(
        public ContractPaymentOrder $paymentOrder,
        #[Assert\Range(min: 1, max: 28, notInRangeMessage: 'Укажите число месяца от 1 до 28.')]
        public ?int $paymentDueDay,
    ) {
    }
}
