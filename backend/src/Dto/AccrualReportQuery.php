<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\ContractAccrualType;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AccrualReportQuery
{
    public function __construct(
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(100000)]
        public int $page = 1,
        #[Assert\Date]
        #[Assert\Regex('/^\d{4}-\d{2}-01$/D')]
        public ?string $periodMonth = null,
        #[Assert\Positive]
        public ?int $renterId = null,
        #[Assert\Positive]
        public ?int $objectId = null,
        #[Assert\NotEqualTo(value: ContractAccrualType::SecurityDeposit)]
        public ?ContractAccrualType $accrualType = null,
        public bool $noAccruals = false,
        #[Assert\Regex('/^-?[a-zA-Z][a-zA-Z0-9]{0,40}$/D')]
        public ?string $sort = null,
        public bool $discountOnly = false,
        #[Assert\Range(min: 1, max: 100)]
        public int $pageSize = 20,
    ) {
    }
}
