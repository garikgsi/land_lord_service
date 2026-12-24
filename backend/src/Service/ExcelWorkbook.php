<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ExcelDate;
use App\Dto\ExcelSheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class ExcelWorkbook
{
    public const MEDIA_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public const DATE_FORMAT = 'dd.mm.yyyy';
    public const DATE_TIME_FORMAT = 'dd.mm.yyyy hh:mm:ss';
    public const MONTH_FORMAT = '[$-419]mmmm yyyy';

    public function download(string $filename, ExcelSheet ...$sheets): BinaryFileResponse
    {
        $file = tempnam(sys_get_temp_dir(), 'landlord-xlsx-');
        if (false === $file) {
            throw new \RuntimeException('Не удалось подготовить файл Excel.');
        }

        try {
            $writer = new class extends \XLSXWriter {
                protected function writeCell(\XLSXWriter_BuffererWriter &$file, $row_number, $column_number, $value, $num_format_type, $cell_style_idx): void
                {
                    if ($value instanceof ExcelDate) {
                        $num_format_type = 'n_datetime' === $num_format_type ? 'n_datetime' : 'n_date';
                        if (null !== $value->displayFormat) {
                            $formatIndex = self::add_to_list_get_index($this->number_formats, $value->displayFormat);
                            // XLSXWriter stores each style as its number format index followed by its other properties.
                            $styleProperties = strstr($this->cell_styles[$cell_style_idx], ';');
                            $cell_style_idx = self::add_to_list_get_index($this->cell_styles, $formatIndex.$styleProperties);
                        }
                        $value = $value->value;
                    }

                    // The library autodetects formulas even for columns declared as text.
                    if (is_string($value) && str_starts_with($value, '=')) {
                        $cell = self::xlsCell($row_number, $column_number);
                        $file->write('<c r="'.$cell.'" s="'.$cell_style_idx.'" t="inlineStr"><is><t xml:space="preserve">'.self::xmlspecialchars($value).'</t></is></c>');

                        return;
                    }

                    if ($value instanceof \DateTimeInterface) {
                        $value = $value->format('Y-m-d H:i:s');
                    }

                    // Monetary columns in accrual exports can also contain utility statuses.
                    if ('n_numeric' === $num_format_type && !is_numeric($value)) {
                        $num_format_type = 'n_string';
                    }

                    parent::writeCell($file, $row_number, $column_number, $value, $num_format_type, $cell_style_idx);
                }
            };
            foreach ($sheets as $sheet) {
                $this->writeSheet($writer, $sheet);
            }
            $writer->writeToFile($file);
            clearstatcache(true, $file);
            if (!is_file($file) || 0 === filesize($file)) {
                throw new \RuntimeException('Не удалось сохранить файл Excel.');
            }

            $response = new BinaryFileResponse($file);
            $response->headers->set('Content-Type', self::MEDIA_TYPE);
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');

            return $response->deleteFileAfterSend(true);
        } catch (\Throwable $error) {
            if (is_file($file)) {
                unlink($file);
            }

            throw $error;
        }
    }

    private function writeSheet(\XLSXWriter $writer, ExcelSheet $sheet): void
    {
        $columnTypes = [];
        $dateColumns = [];
        $headerStyle = [];
        $rowStyle = [];
        foreach ($sheet->headers as $index => $header) {
            if (isset($sheet->dateFormats[$header])) {
                $dateColumns[] = $index;
            }
            $isMoney = in_array($header, $sheet->moneyHeaders, true);
            $alignment = $isMoney ? ['halign' => 'right'] : [];
            $columnTypes[$header] = $sheet->dateFormats[$header] ?? ($isMoney ? '#,##0.00;[Red]-#,##0.00' : 'string');
            $headerStyle[] = ['font-style' => 'bold', ...$alignment];
            $rowStyle[] = ['wrap_text' => true, 'valign' => 'top', ...$alignment];
        }
        $headerStyle['widths'] = array_map(static fn (string $header): int => max(24, mb_strlen($header) + 4), $sheet->headers);
        $headerStyle['freeze_rows'] = 1;
        $writer->writeSheetHeader($sheet->name, $columnTypes, $headerStyle);
        foreach ($sheet->rows as $row) {
            foreach ($dateColumns as $index) {
                if (isset($row[$index]) && !$row[$index] instanceof ExcelDate) {
                    $row[$index] = new ExcelDate($row[$index]);
                }
            }
            $writer->writeSheetRow($sheet->name, $row, $rowStyle);
        }
    }
}
