<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\RegistryListQuery;
use App\Entity\Contract;
use App\Entity\LandLord;
use App\Entity\Renter;
use App\Event\ContractHistoryAction;
use BcMath\Number;

final readonly class ContractHistoryService
{
    public function __construct(
        private EntityHistoryService $history,
        private ContractHistoryLog $log,
    ) {
    }

    public function list(Contract $contract, RegistryListQuery $input): array
    {
        if (!$contract->isSigned()) {
            return ['items' => [], 'total' => 0, 'page' => $input->page, 'pageSize' => $input->pageSize];
        }
        $versions = ContractTimeline::withArea($this->history->versions($contract), $this->history->versions($contract->getSpace()));
        $events = $this->log->forContract($contract);
        $paymentPercentages = $this->paymentPercentages($events);
        $createdAt = $this->formatTimestamp($versions[0]['valid_from'] ?? null);
        $entries = [];
        $authors = [];
        foreach ($events as $event) {
            $action = ContractHistoryAction::from($event['action']);
            $actor = null === $event['actor_id'] ? null : [
                'id' => (int) $event['actor_id'],
                'name' => $event['actor_name'] ?? $event['email'],
                'email' => $event['email'],
            ];
            if (in_array($action, [ContractHistoryAction::ContractVersion, ContractHistoryAction::SpaceVersion], true)) {
                $authors[$event['occurred_at']] = $actor;
                continue;
            }

            $occurredAt = $this->formatTimestamp($event['occurred_at']);
            if (in_array($action, [ContractHistoryAction::AccrualCreated, ContractHistoryAction::UtilityAccrualCreated], true) && null !== $occurredAt && null !== $createdAt) {
                // Draft and backfilled accruals can predate the first signed version.
                $occurredAt = max($occurredAt, $createdAt);
            }
            $percentage = match ($action) {
                ContractHistoryAction::DiscountApplied => $this->discountPercentage($event['previous_amount'], $event['amount']),
                ContractHistoryAction::PaymentRecorded => $paymentPercentages[$event['id']] ?? null,
                default => null,
            };
            $entries[] = [
                'id' => -(int) $event['id'], 'type' => $action->value,
                'validFrom' => $occurredAt,
                'validTo' => null, 'current' => false, 'actor' => $actor,
                'previousData' => (object) [], 'nextData' => (object) [],
                'details' => [
                    'periodMonth' => $event['period_month'],
                    'amount' => $event['amount'],
                    'previousAmount' => $event['previous_amount'],
                    'paymentDate' => $event['payment_date'],
                    'percentage' => $percentage,
                ],
            ];
        }

        $previous = [];
        foreach ($versions as $index => $row) {
            $moment = null === $row['valid_to'] ? new \DateTimeImmutable() : (new \DateTimeImmutable($row['valid_to'], new \DateTimeZone('UTC')))->modify('-1 microsecond');
            $renter = $this->history->stateAt(Renter::class, (int) $row['renter_id'], $moment);
            $landLord = $this->history->stateAt(LandLord::class, (int) $row['land_lord_id'], $moment);
            $data = [
                'contractNum' => $row['contract_num'], 'contractDate' => $row['contract_date'],
                'expiryDate' => $row['expiry_date'], 'monthlyPayment' => $row['monthly_payment'],
                'square' => $row['square'],
                'securityPayment' => $row['security_payment'], 'annulmentDate' => $row['annulment_date'],
                'increaseDate' => $row['increase_date'], 'increasePercent' => $row['increase_percent'],
                'indexationOnRenewal' => $row['indexation_on_renewal'],
                'utilityPayment' => $row['utility_payment'],
                'paymentOrder' => $row['payment_order'],
                'paymentPeriod' => $row['payment_period'],
                'paymentDueDay' => null === $row['payment_due_day'] ? null : (int) $row['payment_due_day'],
                'increaseIntervalMonths' => $row['increase_interval_months'],
                'lastIndexationDate' => $row['last_indexation_date'],
                'renter' => ['id' => (int) $row['renter_id'], 'name' => $renter['name'] ?? '—'],
                'landLord' => ['id' => (int) $row['land_lord_id'], 'name' => $landLord['name'] ?? '—'],
                'contractTypeId' => (int) $row['contract_type_id'],
            ];
            $type = 0 === $index ? 'created' : (
                $data['annulmentDate'] !== $previous['annulmentDate'] ? 'termination' : (
                    $data['lastIndexationDate'] !== $previous['lastIndexationDate'] || $data['increaseDate'] !== $previous['increaseDate'] || $data['increasePercent'] !== $previous['increasePercent'] || $data['increaseIntervalMonths'] !== $previous['increaseIntervalMonths']
                        ? 'indexation' : 'amendment'
                )
            );
            $entries[] = [
                'id' => $index + 1, 'type' => $type,
                'validFrom' => $this->formatTimestamp($row['valid_from']),
                'validTo' => $this->formatTimestamp($row['valid_to']),
                'current' => null === $row['valid_to'],
                'actor' => $authors[$row['valid_from']] ?? null,
                'details' => null,
                'previousData' => (object) $previous, 'nextData' => (object) $data,
            ];
            $previous = $data;
        }

        usort(
            $entries,
            static fn (array $left, array $right): int => [$right['validFrom'] ?? '', $right['id'] < 0, abs($right['id'])] <=> [$left['validFrom'] ?? '', $left['id'] < 0, abs($left['id'])]
        );

        ListSort::rows($entries, $input->sort, [
            'dateLabel' => static fn (array $entry) => $entry['validFrom'],
            'title' => static fn (array $entry) => $entry['type'],
            'actor' => static fn (array $entry) => $entry['actor']['name'] ?? null,
        ]);

        return ['items' => array_slice($entries, ($input->page - 1) * $input->pageSize, $input->pageSize), 'total' => count($entries), 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    /** Events are in occurrence order, with legacy cancellations of unknown date first. */
    private function paymentPercentages(array $events): array
    {
        $paid = [];
        $accrued = [];
        $undated = [];
        $percentages = [];
        $zero = new Number('0');

        foreach ($events as $event) {
            $period = $event['period_month'];
            if (null === $period || null === $event['amount']) {
                continue;
            }
            $action = ContractHistoryAction::from($event['action']);
            $amount = new Number($event['amount']);
            $id = (int) $event['id'];

            if (ContractHistoryAction::PaymentCancelled === $action && null === $event['occurred_at']) {
                $undated[$period] = [
                    'amount' => ($undated[$period]['amount'] ?? $zero)->add($amount),
                    'lastId' => $id,
                ];
                continue;
            }

            // The migration logged undated cancellations after the old payments and before new operations.
            if (isset($undated[$period]) && $id > $undated[$period]['lastId']) {
                $paid[$period] = ($paid[$period] ?? $zero)->sub($undated[$period]['amount']);
                unset($undated[$period]);
            }

            if (in_array($action, [ContractHistoryAction::PaymentCancelled, ContractHistoryAction::DepositCreditCancelled, ContractHistoryAction::WalletCreditCancelled], true)) {
                $paid[$period] = ($paid[$period] ?? $zero)->sub($amount);
            } elseif (in_array($action, [ContractHistoryAction::PaymentRecorded, ContractHistoryAction::DepositCredited, ContractHistoryAction::WalletCredited], true)) {
                $previous = $paid[$period] ?? $zero;
                $paid[$period] = $previous->add($amount);
                if (!isset($accrued[$period])) {
                    continue;
                }

                // For older payments use a percentage only if possible cancellation dates cannot change it.
                $lowerPrevious = $previous->sub($undated[$period]['amount'] ?? $zero);
                $lower = $amount->add($lowerPrevious->compare($zero) < 0 ? $zero : $lowerPrevious);
                $due = $accrued[$period];
                if ($lower->compare($due) >= 0) {
                    $percentages[$id] = '100';
                } elseif (0 === $lower->compare($paid[$period])) {
                    $percentages[$id] = (string) $lower->mul(100)->div($due, 6);
                }
            } else {
                $accrued[$period] = $amount;
            }
        }

        return $percentages;
    }

    private function discountPercentage(?string $previous, string $amount): ?string
    {
        if (null === $previous) {
            return null;
        }

        $before = new Number($previous);

        return $before->compare(0) > 0
            ? (string) $before->sub($amount)->mul(100)->div($before, 7)->round(6)
            : null;
    }

    private function formatTimestamp(?string $timestamp): ?string
    {
        return null === $timestamp ? null : (new \DateTimeImmutable($timestamp, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }
}
