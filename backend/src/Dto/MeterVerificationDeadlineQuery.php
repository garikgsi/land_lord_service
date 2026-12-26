<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class MeterVerificationDeadlineQuery
{
    public function __construct(
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(100000)]
        public int $page = 1,
        #[Assert\Positive]
        public ?int $objectId = null,
        public bool $overdueOnly = false,
        #[Assert\Choice(choices: ['name', '-name', 'objectName', '-objectName', 'nextVerificationDate', '-nextVerificationDate'])]
        public string $sort = 'nextVerificationDate',
        #[Assert\Range(min: 1, max: 100)]
        public int $pageSize = 20,
    ) {
    }
}
