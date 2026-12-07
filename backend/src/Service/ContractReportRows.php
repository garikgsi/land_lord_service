<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ContractAccrualType;
use App\Entity\UtilityAccrualStatus;
use App\Exception\InputException;

final class ContractReportRows
{
    public const INTERVENTION_HEADERS = [
        'interventionDate' => 'Дата вмешательства', 'reason' => 'Причина', 'contractNum' => 'Договор',
        'object' => 'Объект', 'space' => 'Помещение', 'partyLabel' => 'Арендатор / поставщик',
    ];
    public const ACCRUAL_MONEY_HEADERS = ['amount' => 'Начислено, руб', 'payment' => 'Оплачено, руб', 'remainingAmount' => 'Долг, руб'];
    public const ACCRUAL_HEADERS = [
        'objectName' => 'Объект', 'renterName' => 'Арендатор', 'accrualType' => 'Тип начисления', 'periodMonth' => 'Период',
        ...self::ACCRUAL_MONEY_HEADERS,
    ];

    public function select(array $headers, iterable $rows, ?string $columns): array
    {
        if (null === $columns) {
            return [array_values($headers), $rows];
        }
        $requested = array_fill_keys(explode(',', $columns), true);
        $selected = array_intersect_key($headers, $requested);
        if ([] === $selected) {
            throw new InputException('columns', 'Выберите хотя бы один столбец для Excel.');
        }
        $indices = [];
        foreach (array_keys($headers) as $index => $key) {
            if (isset($selected[$key])) {
                $indices[$index] = true;
            }
        }
        $projected = (static function () use ($rows, $indices): iterable {
            foreach ($rows as $row) {
                yield array_values(array_intersect_key($row, $indices));
            }
        })();

        return [array_values($selected), $projected];
    }

    public function interventions(array $items): iterable
    {
        foreach ($items as $item) {
            yield [
                $this->date($item['interventionDate']).($item['overdue'] ? "\nПросрочено" : ''),
                'expiry' === $item['reason'] ? 'Продление договора' : 'Индексация',
                $item['contractNum']."\n".('rental' === $item['contractType'] ? 'Аренда' : 'Коммуналка'),
                $item['object']['name'],
                $item['space']['name'] ?? '—',
                $item['renter']['name'] ?? $item['unityProvider']['name'] ?? '—',
            ];
        }
    }

    public function accruals(array $items, bool $notes = false): iterable
    {
        $months = new \IntlDateFormatter('ru_RU', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', pattern: 'LLLL yyyy');
        foreach ($items as $item) {
            $type = ContractAccrualType::from($item['accrualType']);
            $period = ContractAccrualType::SecurityDeposit === $type
                ? '—'
                : $months->format(new \DateTimeImmutable($item['periodMonth'], new \DateTimeZone('UTC')));
            $identity = [$item['objectName'], $item['renterName'], $type->label(), $period];

            if ($notes) {
                yield [...$identity, ...$this->accrualNotes($item)];
                continue;
            }

            if (null !== $item['utility']) {
                $status = UtilityAccrualStatus::from($item['utility']['status']);
                yield [
                    ...$identity,
                    UtilityAccrualStatus::Cancelled === $status ? 'Отменено' : '✓',
                    match ($status) {
                        UtilityAccrualStatus::Paid => 'Полностью',
                        UtilityAccrualStatus::Partial => 'Частично',
                        default => '—',
                    },
                    match ($status) {
                        UtilityAccrualStatus::Unpaid, UtilityAccrualStatus::Partial => 'Да',
                        UtilityAccrualStatus::Paid => 'Нет',
                        UtilityAccrualStatus::Cancelled => '—',
                    },
                ];
                continue;
            }

            yield [...$identity, $item['amount'], $item['payment']['amount'] ?? '0', $item['remainingAmount']];
        }
    }

    public function hasAccrualNotes(array $items, array $headers): bool
    {
        $includeAccrual = in_array(self::ACCRUAL_HEADERS['amount'], $headers, true);
        $includePayment = in_array(self::ACCRUAL_HEADERS['payment'], $headers, true);

        foreach ($items as $item) {
            if (($includeAccrual && null !== $item['adjustment']) || ($includePayment && null !== $item['payment'])) {
                return true;
            }
        }

        return false;
    }

    private function accrualNotes(array $item): array
    {
        $accrued = match ($item['adjustment']) {
            'holiday' => 'КАНИКУЛЫ',
            'discount' => $this->discount($item['discount']),
            default => '',
        };
        $paid = ($item['payment']['fullyPaid'] ?? false) ? 'Полностью' : implode(', ', array_map(
            fn (array $payment): string => $this->money($payment['amount']).' · '.$this->date($payment['date']),
            $item['payments'],
        ));

        return [$accrued, $paid, ''];
    }

    private function money(string $value): string
    {
        [$whole, $fraction] = explode('.', bcround($value, 2));

        return preg_replace('/\B(?=(\d{3})+(?!\d))/', "\u{00A0}", $whole).','.$fraction;
    }

    private function discount(?array $discount): string
    {
        if (null === $discount) {
            return 'СКИДКА';
        }

        return sprintf('СКИДКА (%s %%) = %s', bcround($discount['percent'], 0), $this->money($discount['amount']));
    }

    private function date(string $date): string
    {
        return implode('.', array_reverse(explode('-', $date)));
    }
}
