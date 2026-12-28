<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final readonly class NotificationDeliveryWindow
{
    public const WORKWEEK = [1, 2, 3, 4, 5];

    private const TIME = '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D';

    /** @param list<int>|null $weekdays ISO weekdays starting with Monday */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: self::TIME, message: 'Укажите время в формате ЧЧ:ММ.')]
        public string $start,
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: self::TIME, message: 'Укажите время в формате ЧЧ:ММ.')]
        #[Assert\GreaterThan(propertyPath: 'start', message: 'Время окончания должно быть позже начала.')]
        public string $end,
        public bool $enabled,
        #[Assert\Count(min: 1, max: 7, minMessage: 'Выберите хотя бы один день недели.')]
        #[Assert\All([new Assert\Type('integer'), new Assert\Range(min: 1, max: 7)])]
        #[Assert\Unique]
        public ?array $weekdays = null,
        public ?bool $excludeHolidays = null,
    ) {
    }

    #[Assert\Callback]
    public function validateWeekdays(ExecutionContextInterface $context): void
    {
        if (null !== $this->weekdays && !array_is_list($this->weekdays)) {
            $context->buildViolation('Передайте список дней недели.')->atPath('weekdays')->addViolation();
        }
    }

    public static function standard(): self
    {
        return new self('10:00', '18:00', true, self::WORKWEEK, true);
    }
}
