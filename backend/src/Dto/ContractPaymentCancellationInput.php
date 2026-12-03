<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ContractPaymentCancellationInput
{
    public function __construct(
        #[Assert\Count(min: 1)]
        #[Assert\Unique]
        #[Assert\All([new Assert\Type('integer'), new Assert\Positive()])]
        public array $paymentIds,
    ) {
    }
}
