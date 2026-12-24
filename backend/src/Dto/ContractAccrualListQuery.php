<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\ContractAccrualType;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ContractAccrualListQuery
{
    public function __construct(
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(100000)]
        public int $page = 1,
        #[Assert\Regex('/^-?[a-zA-Z][a-zA-Z0-9]{0,40}$/D')]
        public ?string $sort = null,
        #[Assert\Date]
        #[Assert\Regex('/^\d{4}-\d{2}-01$/D')]
        public ?string $periodMonth = null,
        public ?ContractAccrualType $accrualType = null,
        #[Assert\Positive]
        public ?int $accrualId = null,
        #[Assert\Range(min: 1, max: 100)]
        public int $pageSize = 20,
    ) {
    }
}
