<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ObjectTaxReportQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: 9999)]
        public ?int $year = null,
        #[Assert\Positive]
        public ?int $objectId = null,
        #[Assert\Positive]
        public ?int $taxId = null,
        #[Assert\Positive]
        public ?int $contractorId = null,
        #[Assert\Choice(choices: ['notAccrued', 'unpaid', 'partial', 'paid', 'debt'])]
        public ?string $status = null,
        public bool $noAccruals = false,
        public bool $unpaidOrUnaccrued = false,
    ) {
    }
}
