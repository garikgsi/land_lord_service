<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\ContractAccrualType;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AccrualRegistryQuery
{
    public function __construct(
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(100000)]
        public int $page = 1,
        public bool $activeOnly = true,
        public ?bool $debtOnly = null,
        #[Assert\Date]
        #[Assert\Regex('/^\d{4}-\d{2}-01$/D')]
        public ?string $periodMonth = null,
        #[Assert\Positive]
        public ?int $renterId = null,
        #[Assert\Positive]
        public ?int $objectId = null,
        public ?bool $unpaidOnly = null,
        #[Assert\Regex('/^-?[a-zA-Z][a-zA-Z0-9]{0,40}$/D')]
        public ?string $sort = null,
        #[Assert\Length(max: 255)]
        #[Assert\Regex('/^[a-zA-Z][a-zA-Z0-9]*(?:,[a-zA-Z][a-zA-Z0-9]*)*$/D')]
        public ?string $columns = null,
        public ?ContractAccrualType $accrualType = null,
        public bool $allPeriods = false,
        #[Assert\Range(min: 1, max: 100)]
        public int $pageSize = 20,
    ) {
    }
}
