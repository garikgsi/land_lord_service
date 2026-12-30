<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ExcelDate;
use App\Dto\ExcelSheet;
use App\Entity\ContractAccrualType;
use App\Entity\UtilityAccrualStatus;
use App\Exception\InputException;

final class ContractReportRows
{
    public const INTERVENTION_HEADERS = [
        'interventionDate' => 'Дата вмешательства', 'reason' => 'Причина', 'contractNum' => 'Договор',
        'object' => 'Объект', 'space' => 'Помещение', 'partyLabel' => 'Арендатор / поставщик',
    ];
    private const ACCRUAL_MONEY_HEADERS = ['amount' => 'Начислено, руб', 'payment' => 'Оплачено, руб', 'remainingAmount' => 'Долг, руб'];
    private const ACCRUAL_HEADERS = [
        ...self::ACCRUAL_IDENTITY_HEADERS,
        ...self::ACCRUAL_MONEY_HEADERS,
        'paymentDueDate' => 'Оплатить до',
    ];
    private const DETAILED_ACCRUAL_HEADERS = [
        ...self::ACCRUAL_IDENTITY_HEADERS,
        'amount' => self::ACCRUAL_MONEY_HEADERS['amount'],
        'payment' => self::ACCRUAL_MONEY_HEADERS['payment'],
        'paymentDate' => 'Дата оплаты',
        'remainingAmount' => self::ACCRUAL_MONEY_HEADERS['remainingAmount'],
        'comment' => 'Комментарий',
    ];

    private const ACCRUAL_IDENTITY_HEADERS = [
        'objectName' => 'Объект', 'renterName' => 'Арендатор', 'accrualType' => 'Тип начисления', 'periodMonth' => 'Период',
    ];

    public function select(array $headers, iterable $rows, ?string $columns, array $requiredColumns = []): array
    {
        if (null === $columns) {
            return [array_values($headers), $rows];
        }
        $requested = array_fill_keys(explode(',', $columns), true);
        if ([] === array_intersect_key($headers, $requested)) {
            throw new InputException('columns', 'Выберите хотя бы один столбец для Excel.');
        }
        $selected = array_intersect_key($headers, $requested + array_fill_keys($requiredColumns, true));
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
                $item['interventionDate'],
                ('expiry' === $item['reason'] ? 'Продление договора' : 'Индексация').($item['overdue'] ? "\nПросрочено" : ''),
                $item['contractNum']."\n".$item['contractTypeLabel'],
                $item['object']['name'],
                $item['space']['name'] ?? '—',
                $item['renter']['name'] ?? $item['unityProvider']['name'] ?? '—',
            ];
        }
    }

    public function accrualSheet(array $items, ?string $columns, bool $paymentDetails): ExcelSheet
    {
        $headers = self::ACCRUAL_HEADERS;
        $dateFormats = [self::ACCRUAL_IDENTITY_HEADERS['periodMonth'] => ExcelWorkbook::MONTH_FORMAT];
        $requiredColumns = ['paymentDueDate'];
        if (!$paymentDetails) {
            $dateFormats[$headers['paymentDueDate']] = ExcelWorkbook::DATE_FORMAT;
        }
        if ($paymentDetails) {
            $headers = self::DETAILED_ACCRUAL_HEADERS;
            $dateFormats[$headers['paymentDate']] = ExcelWorkbook::DATE_FORMAT;
            $requiredColumns = ['payment', 'paymentDate', 'comment'];
        }
        [$headers, $rows] = $this->select($headers, $this->accrualRows($items, $paymentDetails), $columns, $requiredColumns);

        return new ExcelSheet(
            $paymentDetails ? 'Начисления' : 'Отчет по долгам',
            $headers,
            $rows,
            moneyHeaders: array_values(self::ACCRUAL_MONEY_HEADERS),
            dateFormats: $dateFormats,
        );
    }

    private function accrualRows(array $items, bool $paymentDetails): iterable
    {
        foreach ($items as $item) {
            $identity = array_values($this->accrualIdentity($item));
            if (null !== $item['utility']) {
                $status = UtilityAccrualStatus::from($item['utility']['status']);
                $row = [
                    ...$identity,
                    UtilityAccrualStatus::Cancelled === $status ? 'Отменено' : '✓',
                    match ($status) {
                        UtilityAccrualStatus::Paid => 'Полностью',
                        UtilityAccrualStatus::Partial => 'Частично',
                        default => '—',
                    },
                ];
                $remaining = match ($status) {
                    UtilityAccrualStatus::Unpaid, UtilityAccrualStatus::Partial => $item['utility']['hasDebt'] ? 'Да' : 'Нет',
                    UtilityAccrualStatus::Paid => 'Нет',
                    UtilityAccrualStatus::Cancelled => '—',
                };
                yield $paymentDetails ? [...$row, null, $remaining, null] : [...$row, $remaining, $item['paymentDueDate']];
                continue;
            }

            if (!$paymentDetails) {
                yield [...$identity, $item['amount'], $item['payment']['amount'] ?? '0', $item['debtAmount'], $item['paymentDueDate']];
                continue;
            }

            $comment = $this->accrualComment($item);
            $payments = $item['payments'] ?: [['amount' => '0', 'date' => null]];
            foreach ($payments as $index => $payment) {
                // Count the accrual and its remaining balance once when the sheet is summed.
                $firstRow = 0 === $index;
                $applied = $payment['appliedAmount'] ?? $payment['amount'];
                $note = ($payment['isWalletCredit'] ?? false) ? 'Оплата из кошелька' : '';
                if ($applied !== $payment['amount']) {
                    $note = trim($note.' (сумма платежа '.$this->money($payment['amount']).' руб.)');
                }
                yield [
                    ...$identity,
                    $firstRow ? $item['amount'] : null,
                    $applied,
                    $payment['date'],
                    $firstRow ? $item['debtAmount'] : null,
                    implode(', ', array_filter([$comment, $note])),
                ];
            }
        }
    }

    private function accrualIdentity(array $item): array
    {
        $type = ContractAccrualType::from($item['accrualType']);

        return [
            'objectName' => $item['objectName'],
            'renterName' => $item['renterName'],
            'accrualType' => $type->label(),
            'periodMonth' => ContractAccrualType::SecurityDeposit === $type ? null : $this->excelPeriod($item['periodMonth'], $item['billingMonths']),
        ];
    }

    private function excelPeriod(string $start, int $months): string|ExcelDate
    {
        return match ($months) {
            3 => new ExcelDate(
                $start,
                displayFormat: sprintf('"%d-й квартал "yyyy', intdiv((int) substr($start, 5, 2) - 1, 3) + 1),
            ),
            12 => new ExcelDate($start, displayFormat: 'yyyy" год"'),
            default => $start,
        };
    }

    private function accrualComment(array $item): string
    {
        $accrued = match ($item['adjustment']) {
            'manual' => 'Ручная корректировка',
            'holiday' => 'КАНИКУЛЫ',
            'discount' => $this->discount($item['discount']),
            default => '',
        };
        $paid = ($item['payment']['fullyPaid'] ?? false) ? 'Полностью' : '';

        return implode(', ', array_filter([$accrued, $paid]));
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
}
