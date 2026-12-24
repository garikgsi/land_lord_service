<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final readonly class ObjectContractListQuery
{
    public function __construct(
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(100000)]
        public int $page = 1,
        #[Assert\Length(max: 120)]
        public string $query = '',
        #[Assert\Choice(choices: ['all', 'signing', 'active', 'upcoming', 'finished', 'cancelled'])]
        public string $status = 'all',
        #[Assert\Positive]
        public ?int $contractTypeId = null,
        #[Assert\Date]
        public ?string $periodFrom = null,
        #[Assert\Date]
        public ?string $periodTo = null,
        #[Assert\Regex('/^-?[a-zA-Z][a-zA-Z0-9]{0,40}$/D')]
        public ?string $sort = null,
        #[Assert\Range(min: 1, max: 100)]
        public int $pageSize = 20,
    ) {
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if (null !== $this->periodFrom && null !== $this->periodTo && $this->periodFrom > $this->periodTo) {
            $context->buildViolation('Начало периода не может быть позже окончания.')->atPath('periodFrom')->addViolation();
        }
    }
}
