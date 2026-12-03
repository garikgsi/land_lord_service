<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Contract;
use App\Event\ContractHistoryEvent;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ContractHistoryLog
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function isAvailable(): bool
    {
        return (bool) $this->em->getConnection()->fetchOne("SELECT to_regclass('contract_history_events') IS NOT NULL");
    }

    public function append(ContractHistoryEvent $event): void
    {
        if (!$this->isAvailable()) {
            return;
        }

        $this->em->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO contract_history_events
                    (contract_id, action, actor_id, period_month, amount, previous_amount, payment_date, occurred_at, space_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, COALESCE(?::timestamp, clock_timestamp() AT TIME ZONE 'UTC'), ?)
                SQL,
            [
                $event->contractId, $event->action->value, $event->actorId, $event->periodMonth,
                $event->amount, $event->previousAmount, $event->paymentDate,
                $event->occurredAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'), $event->spaceId,
            ],
        );
    }

    public function forContract(Contract $contract): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        return $this->em->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT event.*, account.email,
                       NULLIF(TRIM(CONCAT_WS(' ', account.firstname, account.lastname)), '') AS actor_name
                FROM contract_history_events event
                LEFT JOIN users account ON account.id = event.actor_id
                WHERE event.contract_id = ? OR event.space_id = ?
                ORDER BY event.occurred_at NULLS FIRST, event.id
                SQL,
            [$contract->getId(), $contract->getSpace()->getId()],
        );
    }
}
