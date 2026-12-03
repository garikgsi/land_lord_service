<?php

declare(strict_types=1);

namespace App\Event;

final readonly class ContractHistoryEvent
{
    public function __construct(
        public int $contractId,
        public ContractHistoryAction $action,
        public ?int $actorId,
        public ?string $periodMonth = null,
        public ?string $amount = null,
        public ?string $previousAmount = null,
        public ?string $paymentDate = null,
        public ?\DateTimeImmutable $occurredAt = null,
        public ?int $spaceId = null,
    ) {
    }
}
