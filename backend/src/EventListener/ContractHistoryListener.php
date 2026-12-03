<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Event\ContractHistoryEvent;
use App\Service\ContractHistoryLog;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class ContractHistoryListener
{
    public function __construct(private ContractHistoryLog $history)
    {
    }

    public function __invoke(ContractHistoryEvent $event): void
    {
        $this->history->append($event);
    }
}
