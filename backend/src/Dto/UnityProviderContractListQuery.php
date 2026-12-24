<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class UnityProviderContractListQuery
{
    public function __construct(
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(100000)]
        public int $page = 1,
        #[Assert\Length(max: 120)]
        public string $query = '',
        #[Assert\Positive]
        public ?int $unityProviderId = null,
        #[Assert\Positive]
        public ?int $unityId = null,
        #[Assert\Choice(choices: ['all', 'active', 'suspended', 'finished'])]
        public string $status = 'all',
        public bool $withMeters = false,
        public bool $showDeleted = false,
        #[Assert\Regex('/^-?[a-zA-Z][a-zA-Z0-9]{0,40}$/D')]
        public ?string $sort = null,
        #[Assert\Range(min: 1, max: 100)]
        public int $pageSize = 20,
    ) {
    }
}
