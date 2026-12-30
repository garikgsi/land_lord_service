<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ExcelSheet;
use App\Service\ContractReportRows;
use App\Service\ExcelWorkbook;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ExcelWorkbookTest extends TestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    public function testReportsExportPeriodsAsDatesAndMoneyAsNumbers(bool $paymentDetails): void
    {
        $rent = [
            'objectName' => 'Объект',
            'renterName' => 'Арендатор',
            'accrualType' => 'rent',
            'periodMonth' => '2027-02-01',
            'billingMonths' => 1,
            'utility' => null,
            'amount' => '1200.34',
            'payment' => ['amount' => '1200.34'],
            'debtAmount' => '0.00',
            'paymentDueDate' => '2027-02-05',
            'adjustment' => null,
            'payments' => [['amount' => '1200.34', 'date' => '2027-02-10']],
        ];
        $items = [
            $rent,
            [...$rent, 'periodMonth' => '2027-10-01', 'billingMonths' => 3, 'payments' => [], 'payment' => null, 'debtAmount' => '1200.34'],
            [...$rent, 'periodMonth' => '2028-01-01', 'billingMonths' => 12, 'amount' => '-10.50'],
            [...$rent, 'accrualType' => 'securityDeposit'],
            [...$rent, 'accrualType' => 'utility', 'utility' => ['status' => 'paid']],
        ];
        $report = new ContractReportRows()->accrualSheet($items, 'periodMonth,amount,payment,remainingAmount', $paymentDetails);
        $response = new ExcelWorkbook()->download('report.xlsx', $report);
        $path = $response->getFile()->getPathname();
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($path));

        try {
            $xml = $this->worksheetXml($archive, 'xl/worksheets/sheet1.xml');
            $styles = $this->worksheetXml($archive, 'xl/styles.xml');
            $assertNumber = static function (string $cell, string $value, string $format) use ($xml, $styles): void {
                $address = sprintf('//s:c[@r="%s"]', $cell);
                self::assertSame('n', $xml->evaluate('string('.$address.'/@t)'));
                self::assertSame($value, $xml->evaluate('string('.$address.'/s:v)'));
                $style = 1 + (int) $xml->evaluate('string('.$address.'/@s)');
                $formatId = $styles->evaluate(sprintf('string(//s:cellXfs/s:xf[%d]/@numFmtId)', $style));
                self::assertSame($format, $styles->evaluate(sprintf('string(//s:numFmt[@numFmtId="%s"]/@formatCode)', $formatId)));
            };

            $assertNumber('A2', '46419', '[$-419]mmmm\ yyyy');
            $assertNumber('A3', '46661', '"4-й квартал "yyyy');
            $assertNumber('A4', '46753', 'yyyy" год"');
            self::assertSame(0.0, $xml->evaluate('count(//s:c[@r="A5"]/*)'));
            $assertNumber('A6', '46419', '[$-419]mmmm\ yyyy');

            $moneyFormat = '#,##0.00;[Red]\-#,##0.00';
            $assertNumber('B2', '1200.34', $moneyFormat);
            $assertNumber('B4', '-10.50', $moneyFormat);
            $assertNumber('C2', '1200.34', $moneyFormat);
            $assertNumber('C3', '0', $moneyFormat);
            $assertNumber($paymentDetails ? 'E2' : 'D2', '0.00', $moneyFormat);
            self::assertSame('Полностью', $xml->evaluate('string(//s:c[@r="C6"]/s:is/s:t)'));

            $dateColumn = $paymentDetails ? 'D' : 'E';
            $assertNumber($dateColumn.'2', $paymentDetails ? '46428' : '46423', ExcelWorkbook::DATE_FORMAT);
            if ($paymentDetails) {
                self::assertSame(0.0, $xml->evaluate('count(//s:c[@r="D6"]/*)'));
                self::assertSame(0.0, $xml->evaluate('count(//s:c[@r="D3"]/*)'));
            } else {
                $assertNumber('E6', '46423', ExcelWorkbook::DATE_FORMAT);
            }
        } finally {
            $archive->close();
            unlink($path);
        }
    }

    public function testWalletCreditsAreNotCountedTwiceInDetailedRows(): void
    {
        $rent = [
            'objectName' => 'Объект', 'renterName' => 'Арендатор', 'accrualType' => 'rent',
            'billingMonths' => 1, 'utility' => null, 'amount' => '10000', 'adjustment' => null,
        ];
        $sheet = new ContractReportRows()->accrualSheet([
            [...$rent, 'periodMonth' => '2027-01-01', 'debtAmount' => '0', 'payments' => [
                ['amount' => '11000', 'appliedAmount' => '10000', 'date' => '2027-01-02'],
            ]],
            [...$rent, 'periodMonth' => '2027-02-01', 'debtAmount' => '9000', 'payments' => [
                ['amount' => '1000', 'appliedAmount' => '1000', 'date' => '2027-02-01', 'isWalletCredit' => true],
            ]],
        ], null, true);
        $rows = iterator_to_array($sheet->rows);
        self::assertSame(['10000', '1000'], array_column($rows, 5));
        self::assertStringContainsString("11\u{00A0}000,00", $rows[0][8]);
        self::assertSame('Оплата из кошелька', $rows[1][8]);
    }

    public function testTimestampsKeepTheirTimeAndExcelDateFormat(): void
    {
        $response = new ExcelWorkbook()->download('dates.xlsx', new ExcelSheet(
            'Даты',
            ['Дата и время'],
            [
                [new \DateTimeImmutable('2027-02-10 01:02:04+03:00')],
                [new \DateTimeImmutable('2027-02-10 01:02:03+03:00')],
            ],
            dateFormats: ['Дата и время' => ExcelWorkbook::DATE_TIME_FORMAT],
        ));
        $path = $response->getFile()->getPathname();
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($path));

        try {
            $sheet = new \DOMDocument();
            self::assertTrue($sheet->loadXML($archive->getFromName('xl/worksheets/sheet1.xml')));
            $xml = new \DOMXPath($sheet);
            $xml->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            self::assertSame('n', $xml->evaluate('string(//s:c[@r="A2"]/@t)'));
            self::assertSame('n', $xml->evaluate('string(//s:c[@r="A3"]/@t)'));
            $later = (float) $xml->evaluate('string(//s:c[@r="A2"]/s:v)');
            $earlier = (float) $xml->evaluate('string(//s:c[@r="A3"]/s:v)');
            self::assertGreaterThan($earlier, $later);
            self::assertEqualsWithDelta(46428 + (3600 + 120 + 3) / 86400, $earlier, 0.00000001);
            self::assertEqualsWithDelta(1, ($later - $earlier) * 86400, 0.001);

            $style = 1 + (int) $xml->evaluate('string(//s:c[@r="A2"]/@s)');
            self::assertTrue($sheet->loadXML($archive->getFromName('xl/styles.xml')));
            $styles = new \DOMXPath($sheet);
            $styles->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $formatId = $styles->evaluate(sprintf('string(//s:cellXfs/s:xf[%d]/@numFmtId)', $style));
            self::assertSame('dd.mm.yyyy\ hh:mm:ss', $styles->evaluate(sprintf('string(//s:numFmt[@numFmtId="%s"]/@formatCode)', $formatId)));
        } finally {
            $archive->close();
            unlink($path);
        }
    }

    private function worksheetXml(\ZipArchive $archive, string $entry): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($archive->getFromName($entry)));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return $xpath;
    }
}
