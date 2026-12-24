<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\ContractPaymentOrder;
use App\Entity\ContractPaymentPeriod;
use App\Entity\ContractUtilityPayment;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final readonly class ContractInput
{
    public function __construct(
        #[Assert\Positive(message: 'Выберите объект.')]
        public int $objectId = 0,
        #[Assert\Positive(message: 'Выберите арендатора.')]
        public int $renterId = 0,
        #[Assert\Positive(message: 'Выберите тип договора.')]
        public int $contractTypeId = 1,
        #[Assert\NotBlank(message: 'Укажите номер договора.', normalizer: 'trim')]
        public string $contractNum = '',
        #[Assert\NotBlank(message: 'Укажите начало аренды.')]
        #[Assert\Date(message: 'Укажите корректную дату.')]
        public string $contractDate = '',
        #[Assert\NotBlank(message: 'Укажите окончание аренды.')]
        #[Assert\Date(message: 'Укажите корректную дату.')]
        public string $expiryDate = '',
        #[Assert\NotBlank(message: 'Укажите платёж за период.')]
        #[Assert\Regex(pattern: '/^[0-9]+(?:\.[0-9]+)?$/D', message: 'Введите неотрицательную сумму.')]
        public string $monthlyPayment = '',
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/^[0-9]+(?:\.[0-9]+)?$/D', message: 'Введите неотрицательную сумму.')]
        public string $securityPayment = '0',
        public ?string $square = null,
        public string $spaceName = '',
        #[Assert\Positive]
        public ?int $previousContractId = null,
        public ?string $increaseDate = null,
        #[Assert\Regex(pattern: '/^[0-9]+(?:\.[0-9]+)?$/D', message: 'Введите неотрицательный процент.')]
        public ?string $increasePercent = null,
        public bool $isSigned = true,
        #[Assert\Regex(pattern: '/^[a-f0-9]{64}$/D', message: 'Обновите расчёт и подтвердите начисление.')]
        public ?string $signingConfirmation = null,
        public ?bool $indexationOnRenewal = null,
        public ?bool $hasHoliday = null,
        #[Assert\Date(message: 'Укажите корректную дату.')]
        public ?string $holidayUntil = null,
        #[Assert\Choice(choices: [ContractUtilityPayment::Agent->value, ContractUtilityPayment::Variable->value, ContractUtilityPayment::Independent->value, ContractUtilityPayment::NotAccrued->value], message: 'Выберите способ оплаты коммуналки.')]
        public ?string $utilityPayment = null,
        #[Assert\Choice(choices: [ContractPaymentOrder::Advance->value, ContractPaymentOrder::Credit->value], message: 'Выберите порядок оплаты.')]
        public ?string $paymentOrder = null,
        #[Assert\Choice(choices: [ContractPaymentPeriod::Month->value, ContractPaymentPeriod::Quarter->value, ContractPaymentPeriod::Year->value], message: 'Выберите периодичность.')]
        public ?string $paymentPeriod = null,
        #[Assert\Range(min: 1, max: 31, notInRangeMessage: 'Укажите число месяца от 1 до 31.')]
        public ?int $paymentDueDay = null,
        public ?bool $paymentDueLastDay = null,
    ) {
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if ('' !== $this->contractDate && '' !== $this->expiryDate && $this->expiryDate < $this->contractDate) {
            $context->buildViolation('Окончание не может быть раньше начала аренды.')->atPath('expiryDate')->addViolation();
        }
        if (true === $this->hasHoliday && (null === $this->holidayUntil || '' === $this->holidayUntil)) {
            $context->buildViolation('Укажите дату окончания каникул.')->atPath('holidayUntil')->addViolation();
        } elseif (true !== $this->hasHoliday && null !== $this->holidayUntil) {
            $context->buildViolation('Включите предоставление каникул.')->atPath('holidayUntil')->addViolation();
        }
        if (true === $this->indexationOnRenewal) {
            return;
        }

        $context->getValidator()->inContext($context)->atPath('increaseDate')
            ->validate($this->increaseDate, new Assert\Date(message: 'Укажите корректную дату.'));
        if ((null === $this->increaseDate) !== (null === $this->increasePercent) || '' === $this->increaseDate || '' === $this->increasePercent) {
            $context->buildViolation('Заполните дату и процент индексации вместе либо очистите оба поля.')->atPath('increaseDate')->addViolation();
        }
    }
}
