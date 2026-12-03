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
    public const ACCRUAL_HEADERS = [
        'objectName' => 'Объект', 'renterName' => 'Арендатор', 'accrualType' => 'Тип начисления', 'periodMonth' => 'Назначение',
        'amount' => 'Начислено', 'payment' => 'Оплачено', 'remainingAmount' => 'Долг',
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

    public function accruals(array $items): iterable
    {
        $months = new \IntlDateFormatter('ru_RU', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', pattern: 'LLLL yyyy');
        foreach ($items as $item) {
            $type = ContractAccrualType::from($item['accrualType']);
            $month = $months->format(new \DateTimeImmutable($item['periodMonth'], new \DateTimeZone('UTC')));
            $purpose = ContractAccrualType::SecurityDeposit === $type ? $type->label() : $type->label().' за '.$month;
            if (null !== $item['utility']) {
                $status = UtilityAccrualStatus::from($item['utility']['status']);
                yield [
                    $item['objectName'],
                    $item['renterName'],
                    $type->label(),
                    $purpose,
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

            $accrued = match ($item['adjustment']) {
                'holiday' => 'КАНИКУЛЫ',
                'discount' => $this->money($item['amount'])." ₽\n".$this->discount($item['discount']),
                default => $this->money($item['amount']).' ₽',
            };
            $paid = '—';
            if ($item['payment']['fullyPaid'] ?? false) {
                $paid = 'Полностью';
            } elseif ([] !== $item['payments']) {
                $paid = implode(', ', array_map(
                    fn (array $payment): string => $this->money($payment['amount']).' ₽ '.$this->date($payment['date']),
                    $item['payments'],
                ));
            }

            $remaining = $item['remainingAmount'];
            yield [
                $item['objectName'],
                $item['renterName'],
                $type->label(),
                $purpose,
                $accrued,
                $paid,
                bccomp($remaining, '0', strlen($remaining)) > 0 ? $this->money($remaining).' ₽' : 'Нет',
            ];
        }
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

        [$whole, $fraction] = array_pad(explode('.', $discount['percent'], 2), 2, '');
        $fraction = rtrim($fraction, '0');
        $percent = '' === $fraction ? $whole : $whole.','.$fraction;

        return sprintf('СКИДКА (%s %%) = %s руб.', $percent, $this->money($discount['amount']));
    }

    private function date(string $date): string
    {
        return implode('.', array_reverse(explode('-', $date)));
    }
}
