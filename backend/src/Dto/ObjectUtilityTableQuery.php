<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ObjectUtilityTableQuery
{
    public function __construct(
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(100000)]
        public int $page = 1,
        #[Assert\Positive]
        public ?int $unityProviderId = null,
        #[Assert\Positive]
        public ?int $unityId = null,
        #[Assert\Choice(choices: ['all', 'active', 'suspended', 'finished'])]
        public string $status = 'all',
        public bool $withMeters = false,
        #[Assert\Regex('/^-?[a-zA-Z][a-zA-Z0-9]{0,40}$/D')]
        public ?string $sort = null,
        public bool $showDeleted = false,
        #[Assert\Range(min: 1, max: 100)]
        public int $pageSize = 20,
    ) {
    }
}
