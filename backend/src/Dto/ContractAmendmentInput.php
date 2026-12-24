<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\ContractPaymentOrder;
use App\Entity\ContractPaymentPeriod;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ContractAmendmentInput
{
    public function __construct(
        #[Assert\Positive(message: 'Выберите арендатора.')]
        public int $renterId = 0,
        #[Assert\NotBlank(message: 'Укажите окончание аренды.')]
        #[Assert\Date(message: 'Укажите корректную дату.')]
        public string $expiryDate = '',
        #[Assert\NotBlank(message: 'Укажите платёж за период.')]
        #[Assert\Regex(pattern: '/^[0-9]+(?:\.[0-9]+)?$/D', message: 'Введите неотрицательную сумму.')]
        public string $monthlyPayment = '',
        public ?bool $indexationOnRenewal = null,
        #[Assert\Choice(choices: [ContractPaymentOrder::Advance->value, ContractPaymentOrder::Credit->value], message: 'Выберите порядок оплаты.')]
        public ?string $paymentOrder = null,
        #[Assert\Choice(choices: [ContractPaymentPeriod::Month->value, ContractPaymentPeriod::Quarter->value, ContractPaymentPeriod::Year->value], message: 'Выберите периодичность.')]
        public ?string $paymentPeriod = null,
        #[Assert\Range(min: 1, max: 31, notInRangeMessage: 'Укажите число месяца от 1 до 31.')]
        public ?int $paymentDueDay = null,
        public ?bool $paymentDueLastDay = null,
    ) {
    }
}
