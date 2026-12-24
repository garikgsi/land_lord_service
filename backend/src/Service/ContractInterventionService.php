<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ContractInterventionListQuery;
use App\Dto\ObjectContractListQuery;
use App\Entity\LandLord;
use App\Notification\ContractNotificationEvent;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ContractInterventionService
{
    private const UPCOMING_DAYS = 45;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function list(ContractInterventionListQuery $input, ?\DateTimeImmutable $today = null, bool $paginate = true): array
    {
        $today ??= new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow'));
        [$source, $from, $params] = $this->interventionSelection($input);
        if ($input->upcomingOnly) {
            $from .= ' AND intervention_date BETWEEN :today AND :through';
            $params['today'] = $today->format('Y-m-d');
            $params['through'] = $today->modify('+'.self::UPCOMING_DAYS.' days')->format('Y-m-d');
        }

        $connection = $this->em->getConnection();
        $total = $paginate ? (int) $connection->fetchOne($source.' SELECT COUNT(*)'.$from, $params) : null;
        $order = ListSort::sql($input->sort, [
            'interventionDate' => 'intervention_date', 'reason' => 'reason', 'contractNum' => 'LOWER(contract_num)',
            'object' => 'LOWER(object_name)', 'space' => 'LOWER(space_name)',
            'partyLabel' => 'LOWER(COALESCE(renter_name, provider_name))',
        ], 'intervention_date ASC, contract_id DESC, contract_type ASC, reason ASC');
        $sql = $source.' SELECT e.*, (SELECT color FROM entity_colors WHERE entity_type = :owner_type AND entity_id = e.land_lord_id) AS object_color'.$from.' ORDER BY '.$order;
        $parameters = [...$params, 'owner_type' => LandLord::colorType()];
        if ($paginate) {
            $sql .= ' LIMIT :page_size OFFSET :offset';
            $parameters['page_size'] = $input->pageSize;
            $parameters['offset'] = ($input->page - 1) * $input->pageSize;
        }
        $records = $connection->fetchAllAssociative($sql, $parameters);
        $items = array_map(static fn (array $record): array => [
            'id' => $record['contract_type'].'-'.$record['contract_id'].'-'.$record['reason'], 'contractId' => (int) $record['contract_id'],
            'contractType' => $record['contract_type'], 'contractTypeLabel' => $record['contract_type_label'],
            'isSigned' => null === $record['is_signed'] ? null : 1 === (int) $record['is_signed'],
            'contractNum' => $record['contract_num'], 'interventionDate' => $record['intervention_date'],
            'reason' => $record['reason'], 'overdue' => $record['intervention_date'] < $today->format('Y-m-d'),
            'object' => ['id' => (int) $record['object_id'], 'name' => $record['object_name'], 'color' => $record['object_color']],
            'space' => null === $record['space_id'] ? null : ['id' => (int) $record['space_id'], 'name' => $record['space_name']],
            'renter' => null === $record['renter_id'] ? null : ['id' => (int) $record['renter_id'], 'name' => $record['renter_name']],
            'unityProvider' => null === $record['provider_id'] ? null : ['id' => (int) $record['provider_id'], 'name' => $record['provider_name']],
        ], $records);

        return ['items' => $items, 'total' => $total ?? count($items), 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    public function summary(ContractInterventionListQuery $input, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow'));
        $through = $today->modify('+'.self::UPCOMING_DAYS.' days');
        $todayDate = $today->format('Y-m-d');
        $throughDate = $through->format('Y-m-d');
        [$source, $from, $params] = $this->interventionSelection($input);
        $rows = $this->em->getConnection()->fetchAllAssociative(
            $source.<<<SQL
                SELECT reason,
                       CASE WHEN intervention_date >= :today
                            THEN date_trunc('week', intervention_date)::date END AS week,
                       MIN(intervention_date) AS next_date,
                       COUNT(*) AS total
                $from AND intervention_date <= :through
                GROUP BY reason, week
                ORDER BY week
                SQL,
            [...$params, 'today' => $todayDate, 'through' => $throughDate],
        );

        $weeks = [];
        for ($week = $today->modify('monday this week'); $week <= $through; $week = $week->modify('+1 week')) {
            $weeks[$week->format('Y-m-d')] = [
                'start' => max($week, $today)->format('Y-m-d'),
                'end' => min($week->modify('+6 days'), $through)->format('Y-m-d'),
                'expiry' => 0,
                'indexation' => 0,
            ];
        }

        $upcoming = $overdue = ['expiry' => 0, 'indexation' => 0];
        $next = ['expiry' => null, 'indexation' => null];
        foreach ($rows as $row) {
            $reason = $row['reason'];
            $count = (int) $row['total'];
            if (null === $row['week']) {
                $overdue[$reason] = $count;
                continue;
            }

            $weeks[$row['week']][$reason] = $count;
            $upcoming[$reason] += $count;
            $next[$reason] ??= $row['next_date'];
        }

        return [
            'from' => $todayDate,
            'through' => $throughDate,
            'upcoming' => $upcoming,
            'overdue' => $overdue,
            'next' => $next,
            'weeks' => array_values($weeks),
        ];
    }

    private function interventionSelection(ContractInterventionListQuery $input): array
    {
        $source = $this->source().<<<'SQL'
            , intervention_records AS (
                SELECT 'rental' AS contract_type, contract_type_name AS contract_type_label, CASE WHEN is_signed THEN 1 ELSE 0 END AS is_signed, contract_id, contract_num, intervention_date, reason,
                       object_id, object_name, land_lord_id, space_id, space_name, renter_id, renter_name,
                       NULL::integer AS provider_id, NULL::text AS provider_name
                FROM events WHERE is_signed
                UNION ALL
                SELECT 'utility', 'Коммуналка', NULL::integer, c.id, COALESCE(c.contract_num, '—'), c.expiry_date, 'expiry',
                       o.id, o.name, o.land_lord_id, NULL::integer, NULL::text, NULL::integer, NULL::text, p.id, p.name
                FROM unity_provider_contracts c
                JOIN objects o ON o.id = c.object_id
                JOIN unity_providers p ON p.id = c.unity_provider_id
                WHERE NOT c.is_deleted AND NOT o.is_deleted AND NOT p.is_deleted AND c.expiry_date IS NOT NULL
                  AND (LOWER(COALESCE(c.contract_num, '')) LIKE :query
                       OR LOWER(o.name) LIKE :query OR LOWER(p.name) LIKE :query)
            )
            SQL;
        $params = ['query' => '%'.mb_strtolower(trim($input->query)).'%'];
        $from = ' FROM intervention_records e WHERE 1 = 1';
        if (null !== $input->objectId) {
            $from .= ' AND object_id = :object_id';
            $params['object_id'] = $input->objectId;
        }
        if ('all' !== $input->action) {
            $from .= ' AND reason = :action';
            $params['action'] = $input->action;
        }
        if ('all' !== $input->contractType) {
            $from .= ' AND contract_type = :contract_type';
            $params['contract_type'] = $input->contractType;
        }

        return [$source, $from, $params];
    }

    public function contractPageForObject(int $objectId, ObjectContractListQuery $input): array
    {
        $source = $this->source();
        $from = ' FROM contracts c JOIN spaces s ON s.id = c.space_id JOIN objects o ON o.id = s.object_id
                  JOIN renters r ON r.id = c.renter_id
                  LEFT JOIN events ON events.contract_id = c.id
                  WHERE NOT c.is_deleted AND NOT s.is_deleted AND NOT o.is_deleted AND o.id = :object_id';
        $params = ['query' => '%', 'object_id' => $objectId];
        $renterQuery = mb_strtolower(trim($input->query));
        if ('' !== $renterQuery) {
            $from .= ' AND (strpos(LOWER(r.name), :renter_query) > 0 OR strpos(r.inn, :renter_query) > 0)';
            $params['renter_query'] = $renterQuery;
        }
        if (null !== $input->contractTypeId) {
            $from .= ' AND c.contract_type_id = :contract_type_id';
            $params['contract_type_id'] = $input->contractTypeId;
        }
        $end = 'LEAST(c.expiry_date, c.annulment_date)';
        if (null !== $input->periodFrom || null !== $input->periodTo) {
            $from .= ' AND '.$end.' >= c.contract_date';
        }
        if (null !== $input->periodFrom) {
            $from .= ' AND '.$end.' >= :period_from';
            $params['period_from'] = $input->periodFrom;
        }
        if (null !== $input->periodTo) {
            $from .= ' AND c.contract_date <= :period_to';
            $params['period_to'] = $input->periodTo;
        }
        $from .= match ($input->status) {
            'signing' => ' AND NOT c.is_signed',
            'active' => ' AND c.is_signed AND c.contract_date <= :today AND '.$end.' >= :today',
            'finished' => ' AND c.is_signed AND '.$end.' >= c.contract_date AND '.$end.' < :today',
            'upcoming' => ' AND c.is_signed AND '.$end.' >= c.contract_date AND c.contract_date > :today',
            'cancelled' => ' AND c.is_signed AND '.$end.' < c.contract_date',
            'all' => '',
        };
        if (in_array($input->status, ['active', 'finished', 'upcoming'], true)) {
            $params['today'] = (new \DateTimeImmutable('today'))->format('Y-m-d');
        }
        $connection = $this->em->getConnection();
        $total = (int) $connection->fetchOne($source.' SELECT COUNT(DISTINCT c.id)'.$from, $params);
        $order = ListSort::sql($input->sort, [
            'objectLabel' => 'MIN(LOWER(o.name))', 'renterLabel' => 'MIN(LOWER(r.name))', 'squareLabel' => 'MIN(s.square)',
            'paymentLabel' => 'c.monthly_payment', 'expiryLabel' => $end,
            'indexationLabel' => 'MIN(CASE WHEN events.reason = \'indexation\' THEN events.intervention_date END)', 'percentLabel' => 'c.increase_percent',
            'statusLabel' => 'CASE WHEN NOT c.is_signed THEN 0 WHEN '.$end.' < c.contract_date THEN 1 WHEN '.$end.' < CURRENT_DATE THEN 2 WHEN c.contract_date > CURRENT_DATE THEN 3 ELSE 4 END',
        ], $end.' DESC, c.id DESC');
        $ids = $connection->fetchFirstColumn(
            $source.' SELECT c.id'.$from.' GROUP BY c.id ORDER BY '.$order.' LIMIT :page_size OFFSET :offset',
            [...$params, 'page_size' => $input->pageSize, 'offset' => ($input->page - 1) * $input->pageSize],
        );

        return ['ids' => array_map(intval(...), $ids), 'total' => $total];
    }

    public function requiresAttention(int $contractId, ?\DateTimeImmutable $today = null): bool
    {
        return [] !== array_filter($this->attentionDates($contractId, $today));
    }

    public function attentionDates(int $contractId, ?\DateTimeImmutable $today = null): array
    {
        $records = $this->em->getConnection()->fetchAllAssociative(
            $this->source().<<<'SQL'
                SELECT reason, intervention_date FROM events
                WHERE contract_id = :id AND EXISTS (
                    SELECT 1 FROM notification_types nt
                    WHERE (nt.contract_type_id IS NULL OR nt.contract_type_id = events.contract_type_id)
                      AND nt.event = CASE events.reason WHEN 'expiry' THEN :expiry_type ELSE :indexation_type END
                      AND nt.is_active AND events.intervention_date - nt.days <= :today
                )
                SQL,
            [
                'query' => '%',
                'expiry_type' => ContractNotificationEvent::Expiry->value,
                'indexation_type' => ContractNotificationEvent::Indexation->value,
                'id' => $contractId,
                'today' => ($today ?? new \DateTimeImmutable('today'))->format('Y-m-d'),
            ],
        );
        $dates = ['expiry' => null, 'indexation' => null];
        foreach ($records as $record) {
            $dates[$record['reason']] = $record['intervention_date'];
        }

        return $dates;
    }

    private function source(): string
    {
        return <<<'SQL'
            WITH records AS (
                SELECT c.id AS contract_id, c.is_signed, c.contract_num, c.contract_date, c.annulment_date,
                       LEAST(c.expiry_date, c.annulment_date) AS effective_end,
                       CASE
                           WHEN c.increase_date IS DISTINCT FROM c.last_indexation_date THEN c.increase_date
                           WHEN c.increase_interval_months IS NOT NULL THEN
                               (c.increase_date + make_interval(months => c.increase_interval_months))::date
                       END AS pending_increase_date,
                       s.id AS space_id, s.name AS space_name, o.id AS object_id, o.name AS object_name, o.land_lord_id,
                       r.id AS renter_id, r.name AS renter_name, c.contract_type_id, type.name AS contract_type_name
                FROM contracts c
                JOIN contract_types type ON type.id = c.contract_type_id
                JOIN spaces s ON s.id = c.space_id
                JOIN objects o ON o.id = s.object_id
                JOIN renters r ON r.id = c.renter_id
                WHERE NOT c.is_deleted AND NOT s.is_deleted AND NOT o.is_deleted AND LEAST(c.expiry_date, c.annulment_date) >= c.contract_date
                  AND (LOWER(c.contract_num) LIKE :query OR LOWER(s.name) LIKE :query
                       OR LOWER(o.name) LIKE :query OR LOWER(r.name) LIKE :query)
            ), events AS (
                SELECT records.*, effective_end AS intervention_date, 'expiry' AS reason FROM records
                WHERE annulment_date IS NULL AND NOT EXISTS (
                    SELECT 1 FROM contracts successor
                    WHERE NOT successor.is_deleted AND successor.space_id = records.space_id
                      AND successor.contract_date > records.effective_end
                      AND LEAST(successor.expiry_date, successor.annulment_date) >= successor.contract_date
                )
                UNION ALL
                SELECT records.*, pending_increase_date AS intervention_date, 'indexation' AS reason FROM records
                WHERE pending_increase_date >= contract_date AND pending_increase_date <= effective_end
            )
            SQL;
    }
}
