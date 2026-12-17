<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DealerStatementExcelService
{
    /**
     * Build and stream a formatted .xlsx workbook from DealerController::buildStatementData() output.
     *
     * @param  array<string, mixed>  $statementData
     */
    public function streamWorkbook(array $statementData, string $viewType, string $fileName): StreamedResponse
    {
        $isDetails = strtolower(trim($viewType)) === 'details';

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($isDetails ? 'Transaction Details' : 'Monthly Statement');

        $dealer = $statementData['dealer'] ?? [];
        $company = $statementData['company'] ?? [];
        $period = $statementData['period'] ?? [];
        $summary = $statementData['summary'] ?? [];

        $companyName = (string) ($company['name'] ?? 'Marina Aqua');
        $dealerName = (string) ($dealer['name'] ?? 'Dealer');
        $dealerCode = (string) ($dealer['code'] ?? '');
        $dealerPhone = (string) ($dealer['phone'] ?? '');
        $startDate = (string) ($period['start_date'] ?? '');
        $endDate = (string) ($period['end_date'] ?? '');

        $products = $statementData['products'] ?? [];
        $colCount = $isDetails ? 7 : (4 + count($products));
        $lastColLetter = Coordinate::stringFromColumnIndex(max($colCount, 4));

        // Title & Header Block
        $sheet->setCellValue('A1', strtoupper($companyName));
        $sheet->mergeCells("A1:{$lastColLetter}1");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['argb' => 'FF0F3460']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $reportTitle = $isDetails ? 'DEALER TRANSACTION DETAILS STATEMENT' : 'DEALER MONTHLY STATEMENT';
        $sheet->setCellValue('A2', $reportTitle);
        $sheet->mergeCells("A2:{$lastColLetter}2");
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['argb' => 'FF16213E']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $dealerLabel = trim($dealerName.($dealerCode !== '' ? " ({$dealerCode})" : ''));
        $periodLabel = "Period: {$startDate} to {$endDate}";
        $metaLine = "Dealer: {$dealerLabel}".($dealerPhone !== '' ? " | Phone: {$dealerPhone}" : '')." | {$periodLabel}";
        $sheet->setCellValue('A3', $metaLine);
        $sheet->mergeCells("A3:{$lastColLetter}3");
        $sheet->getStyle('A3')->applyFromArray([
            'font' => ['size' => 9, 'color' => ['argb' => 'FF475569']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        // Summary KPIs Block (Rows 5-6)
        $kpiLabels = [
            'Opening Balance',
            'Refill Count',
            'Refill Amount',
            'Bottle Count',
            'Bottle Amount',
            'Others Payments',
            'Total Charges',
            'Total Payments',
            'Closing Balance',
        ];
        $kpiValues = [
            (float) ($summary['opening_balance'] ?? 0),
            (int) ($summary['refill_count'] ?? 0),
            (float) ($summary['refill_amount'] ?? 0),
            (int) ($summary['bottle_count'] ?? 0),
            (float) ($summary['bottle_amount'] ?? 0),
            (float) ($summary['others_payments'] ?? 0),
            (float) ($summary['total_debit'] ?? 0),
            (float) ($summary['total_credit'] ?? 0),
            (float) ($summary['closing_balance'] ?? 0),
        ];

        $row = 5;
        $sheet->setCellValue("A{$row}", 'Summary Metric');
        $sheet->setCellValue("B{$row}", 'Value');
        $sheet->getStyle("A{$row}:B{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 9, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF0F3460']],
        ]);
        $row++;

        foreach ($kpiLabels as $idx => $label) {
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue("B{$row}", $kpiValues[$idx]);
            $isCount = str_contains($label, 'Count');
            $sheet->getStyle("B{$row}")->getNumberFormat()->setFormatCode($isCount ? '#,##0' : '#,##0.00');
            $sheet->getStyle("A{$row}:B{$row}")->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $row++;
        }

        $row++; // Blank separator row
        $tableHeaderRow = $row;

        if ($isDetails) {
            $headers = ['Date', 'Reference No', 'Type', 'Narration', 'Debit (₹)', 'Credit (₹)', 'Balance (₹)'];
            foreach ($headers as $cIdx => $h) {
                $colLetter = Coordinate::stringFromColumnIndex($cIdx + 1);
                $sheet->setCellValue("{$colLetter}{$row}", $h);
            }
            $this->styleHeaderRow($sheet, "A{$row}:G{$row}");
            $row++;

            $transactions = $statementData['transactions'] ?? [];
            if (empty($transactions)) {
                $sheet->setCellValue("A{$row}", 'No transactions recorded for the selected period.');
                $sheet->mergeCells("A{$row}:G{$row}");
                $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $row++;
            } else {
                foreach ($transactions as $idx => $trx) {
                    $sheet->setCellValue("A{$row}", (string) ($trx['entry_date'] ?? ''));
                    $sheet->setCellValue("B{$row}", (string) ($trx['reference_no'] ?? ''));
                    $sheet->setCellValue("C{$row}", (string) ($trx['type_label'] ?? ''));
                    $sheet->setCellValue("D{$row}", (string) ($trx['narration'] ?? ''));
                    $sheet->setCellValue("E{$row}", (float) ($trx['debit'] ?? 0));
                    $sheet->setCellValue("F{$row}", (float) ($trx['credit'] ?? 0));
                    $sheet->setCellValue("G{$row}", (float) ($trx['balance'] ?? 0));

                    $sheet->getStyle("E{$row}:G{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
                    if ($idx % 2 === 1) {
                        $sheet->getStyle("A{$row}:G{$row}")->getFill()
                            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF8FAFC');
                    }
                    $row++;
                }
            }

            // Totals Row
            $sheet->setCellValue("A{$row}", 'TOTAL');
            $sheet->mergeCells("A{$row}:D{$row}");
            $sheet->setCellValue("E{$row}", (float) ($summary['total_debit'] ?? 0));
            $sheet->setCellValue("F{$row}", (float) ($summary['total_credit'] ?? 0));
            $sheet->setCellValue("G{$row}", (float) ($summary['closing_balance'] ?? 0));
            $sheet->getStyle("E{$row}:G{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
            $this->styleTotalRow($sheet, "A{$row}:G{$row}");
            $row++;
        } else {
            $headers = ['Date', 'Filling'];
            foreach ($products as $prod) {
                $headers[] = (string) ($prod['name'] ?? 'Product');
            }
            $headers[] = 'Cash (₹)';
            $headers[] = 'UPI (₹)';

            foreach ($headers as $cIdx => $h) {
                $colLetter = Coordinate::stringFromColumnIndex($cIdx + 1);
                $sheet->setCellValue("{$colLetter}{$row}", $h);
            }
            $this->styleHeaderRow($sheet, "A{$row}:{$lastColLetter}{$row}");
            $row++;

            $monthlyRows = $statementData['monthly_ledger'] ?? [];
            if (empty($monthlyRows)) {
                $sheet->setCellValue("A{$row}", 'No transactions recorded for the selected period.');
                $sheet->mergeCells("A{$row}:{$lastColLetter}{$row}");
                $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $row++;
            } else {
                foreach ($monthlyRows as $idx => $mRow) {
                    $col = 1;
                    $sheet->setCellValue(Coordinate::stringFromColumnIndex($col++).$row, (string) ($mRow['date'] ?? ''));

                    $filling = (int) ($mRow['filling'] ?? 0);
                    $fCol = Coordinate::stringFromColumnIndex($col++);
                    $sheet->setCellValue("{$fCol}{$row}", $filling);
                    $sheet->getStyle("{$fCol}{$row}")->getNumberFormat()->setFormatCode('#,##0');

                    $prodCounts = $mRow['products'] ?? [];
                    foreach ($products as $prod) {
                        $pId = $prod['id'];
                        $qty = (int) ($prodCounts[$pId] ?? $prodCounts[(string) $pId] ?? 0);
                        $pCol = Coordinate::stringFromColumnIndex($col++);
                        $sheet->setCellValue("{$pCol}{$row}", $qty);
                        $sheet->getStyle("{$pCol}{$row}")->getNumberFormat()->setFormatCode('#,##0');
                    }

                    $cashCol = Coordinate::stringFromColumnIndex($col++);
                    $sheet->setCellValue("{$cashCol}{$row}", (float) ($mRow['cash'] ?? 0));
                    $sheet->getStyle("{$cashCol}{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

                    $upiCol = Coordinate::stringFromColumnIndex($col);
                    $sheet->setCellValue("{$upiCol}{$row}", (float) ($mRow['upi'] ?? 0));
                    $sheet->getStyle("{$upiCol}{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

                    if ($idx % 2 === 1) {
                        $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFill()
                            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF8FAFC');
                    }
                    $row++;
                }
            }

            // Totals Row
            $monthlyTotals = $statementData['monthly_totals'] ?? [];
            $col = 1;
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($col++).$row, 'Monthly Total');

            $fCol = Coordinate::stringFromColumnIndex($col++);
            $sheet->setCellValue("{$fCol}{$row}", (int) ($monthlyTotals['filling'] ?? 0));
            $sheet->getStyle("{$fCol}{$row}")->getNumberFormat()->setFormatCode('#,##0');

            $totalProdCounts = $monthlyTotals['products'] ?? [];
            foreach ($products as $prod) {
                $pId = $prod['id'];
                $qty = (int) ($totalProdCounts[$pId] ?? $totalProdCounts[(string) $pId] ?? 0);
                $pCol = Coordinate::stringFromColumnIndex($col++);
                $sheet->setCellValue("{$pCol}{$row}", $qty);
                $sheet->getStyle("{$pCol}{$row}")->getNumberFormat()->setFormatCode('#,##0');
            }

            $cashCol = Coordinate::stringFromColumnIndex($col++);
            $sheet->setCellValue("{$cashCol}{$row}", (float) ($monthlyTotals['cash'] ?? 0));
            $sheet->getStyle("{$cashCol}{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

            $upiCol = Coordinate::stringFromColumnIndex($col);
            $sheet->setCellValue("{$upiCol}{$row}", (float) ($monthlyTotals['upi'] ?? 0));
            $sheet->getStyle("{$upiCol}{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

            $this->styleTotalRow($sheet, "A{$row}:{$lastColLetter}{$row}");
            $row++;
        }

        // Apply table borders & auto-size columns
        $sheet->getStyle("A{$tableHeaderRow}:{$lastColLetter}".($row - 1))
            ->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));

        $maxCols = max($colCount, 2);
        for ($c = 1; $c <= $maxCols; $c++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);

        return new StreamedResponse(
            function () use ($writer) {
                $writer->save('php://output');
            },
            200,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
                'Cache-Control' => 'max-age=0',
            ]
        );
    }

    private function styleHeaderRow($sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF0F3460']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
    }

    private function styleTotalRow($sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['argb' => 'FF0F3460']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE2E8F0']],
        ]);
    }
}
