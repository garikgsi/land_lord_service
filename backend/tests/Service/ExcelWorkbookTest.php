<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ExcelSheet;
use App\Service\ExcelWorkbook;
use PHPUnit\Framework\TestCase;

final class ExcelWorkbookTest extends TestCase
{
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
}
