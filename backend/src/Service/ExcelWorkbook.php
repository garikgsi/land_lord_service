<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class ExcelWorkbook
{
    public const MEDIA_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * @param iterable<list<string>> $rows
     * @param list<string>           $moneyHeaders
     * @param iterable<list<string>> $notes
     */
    public function download(
        string $filename,
        string $sheet,
        array $headers,
        iterable $rows,
        array $moneyHeaders = [],
        iterable $notes = [],
    ): BinaryFileResponse {
        $file = tempnam(sys_get_temp_dir(), 'landlord-xlsx-');
        if (false === $file) {
            throw new \RuntimeException('Не удалось подготовить файл Excel.');
        }

        try {
            $writer = new class extends \XLSXWriter {
                protected function writeCell(\XLSXWriter_BuffererWriter &$file, $row_number, $column_number, $value, $num_format_type, $cell_style_idx): void
                {
                    // The library autodetects formulas even for columns declared as text.
                    if (is_string($value) && str_starts_with($value, '=')) {
                        $cell = self::xlsCell($row_number, $column_number);
                        $file->write('<c r="'.$cell.'" s="'.$cell_style_idx.'" t="inlineStr"><is><t xml:space="preserve">'.self::xmlspecialchars($value).'</t></is></c>');

                        return;
                    }

                    // Monetary columns in accrual exports can also contain utility statuses.
                    if ('n_numeric' === $num_format_type && !is_numeric($value)) {
                        $num_format_type = 'n_string';
                    }

                    parent::writeCell($file, $row_number, $column_number, $value, $num_format_type, $cell_style_idx);
                }
            };
            $this->writeSheet($writer, $sheet, $headers, $rows, $moneyHeaders);
            if ([] !== $notes) {
                $this->writeSheet($writer, 'Пояснения', $headers, $notes, []);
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

    private function writeSheet(\XLSXWriter $writer, string $sheet, array $headers, iterable $rows, array $moneyHeaders): void
    {
        $columnTypes = [];
        $headerStyle = [];
        $rowStyle = [];
        foreach ($headers as $header) {
            $isMoney = in_array($header, $moneyHeaders, true);
            $alignment = $isMoney ? ['halign' => 'right'] : [];
            $columnTypes[$header] = $isMoney ? '#,##0.00;[Red]-#,##0.00' : 'string';
            $headerStyle[] = ['font-style' => 'bold', ...$alignment];
            $rowStyle[] = ['wrap_text' => true, 'valign' => 'top', ...$alignment];
        }
        $headerStyle['widths'] = array_map(static fn (string $header): int => max(24, mb_strlen($header) + 4), $headers);
        $headerStyle['freeze_rows'] = 1;
        $writer->writeSheetHeader($sheet, $columnTypes, $headerStyle);
        foreach ($rows as $row) {
            $writer->writeSheetRow($sheet, $row, $rowStyle);
        }
    }
}
