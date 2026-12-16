<?php

namespace Tests\Feature;

use Barryvdh\DomPDF\Facade\Pdf;
use Tests\TestCase;

class BottleLedgerPdfLayoutTest extends TestCase
{
    private function buildSampleData(int $rowCount): array
    {
        $productKeys = ['500ml', '1L', '2L'];
        $openingStock = ['500ml' => 100, '1L' => 200, '2L' => 50];

        $dealerRows = [];
        $supplierRows = [];
        for ($d = 1; $d <= $rowCount; $d++) {
            $dealerRows[] = [
                'day' => $d,
                'quantities' => ['500ml' => 10, '1L' => 5, '2L' => 0],
                'products' => ['500ml' => 1000, '1L' => 750, '2L' => 0],
                'total_quantity' => 15,
                'total_amount' => 1750,
            ];
            $supplierRows[] = [
                'day' => $d,
                'quantities' => ['500ml' => 20, '1L' => 10, '2L' => 5],
                'products' => ['500ml' => 1800, '1L' => 1400, '2L' => 900],
                'total_quantity' => 35,
                'total_amount' => 4100,
            ];
        }

        return [
            'meta' => [
                'company_name' => 'Marina Aqua',
                'month_name' => 'December 2026',
                'product_keys' => $productKeys,
                'company_logo' => null,
            ],
            'opening_stock' => $openingStock,
            'dealer_table' => [
                'rows' => $dealerRows,
                'monthly_qty_totals' => ['500ml' => 10 * $rowCount, '1L' => 5 * $rowCount, '2L' => 0],
                'monthly_totals' => ['500ml' => 1000 * $rowCount, '1L' => 750 * $rowCount, '2L' => 0],
                'grand_qty_total' => 15 * $rowCount,
                'grand_total' => 1750 * $rowCount,
            ],
            'supplier_table' => [
                'rows' => $supplierRows,
                'monthly_qty_totals' => ['500ml' => 20 * $rowCount, '1L' => 10 * $rowCount, '2L' => 5 * $rowCount],
                'monthly_totals' => ['500ml' => 1800 * $rowCount, '1L' => 1400 * $rowCount, '2L' => 900 * $rowCount],
                'grand_qty_total' => 35 * $rowCount,
                'grand_total' => 4100 * $rowCount,
            ],
            'stock_register' => [
                [
                    'opening_qty' => 100,
                    'supplier_inward_qty' => 20 * $rowCount,
                    'dealer_outward_qty' => 10 * $rowCount,
                    'damaged_outward_qty' => 0,
                    'closing_qty' => 100 + (10 * $rowCount),
                ],
                [
                    'opening_qty' => 200,
                    'supplier_inward_qty' => 10 * $rowCount,
                    'dealer_outward_qty' => 5 * $rowCount,
                    'damaged_outward_qty' => 0,
                    'closing_qty' => 200 + (5 * $rowCount),
                ],
                [
                    'opening_qty' => 50,
                    'supplier_inward_qty' => 5 * $rowCount,
                    'dealer_outward_qty' => 0,
                    'damaged_outward_qty' => 0,
                    'closing_qty' => 50 + (5 * $rowCount),
                ],
            ],
            'show_decimals' => false,
        ];
    }

    public function test_generated_bottle_ledger_pdf_hides_supplier_amounts_when_visibility_is_off(): void
    {
        $data = $this->buildSampleData(1);
        $data['show_supplier_amounts'] = false;
        $html = view('reports.bottle_ledger_pdf', $data)->render();

        $this->assertSame(4, substr_count($html, '>Amt</th>'));
        $this->assertStringNotContainsString('1,800', $html);
        $this->assertStringNotContainsString('4,100', $html);
        $this->assertStringContainsString('1,000', $html);

        $pdf = Pdf::loadView('reports.bottle_ledger_pdf', $data);
        $pdf->setPaper('a4', 'landscape');

        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_generated_bottle_ledger_pdf_shows_supplier_amounts_when_visibility_is_on(): void
    {
        $data = $this->buildSampleData(1);
        $data['show_supplier_amounts'] = true;
        $html = view('reports.bottle_ledger_pdf', $data)->render();

        $this->assertSame(8, substr_count($html, '>Amt</th>'));
        $this->assertStringContainsString('1,800', $html);
        $this->assertStringContainsString('4,100', $html);
        $this->assertStringContainsString('1,000', $html);

        $pdf = Pdf::loadView('reports.bottle_ledger_pdf', $data);
        $pdf->setPaper('a4', 'landscape');

        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_small_bottle_ledger_keeps_header_and_table_together_on_one_page(): void
    {
        $pdf = Pdf::loadView('reports.bottle_ledger_pdf', $this->buildSampleData(10));
        $pdf->setPaper('a4', 'landscape');
        $pdf->setOption([
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
            'chroot' => [public_path(), base_path(), storage_path()],
            'defaultFont' => 'Noto Sans',
        ]);

        $output = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $output);

        $dompdf = $pdf->getDomPDF();
        $this->assertSame(1, $dompdf->getCanvas()->get_page_count());
    }

    public function test_large_bottle_ledger_paginates_cleanly_across_multiple_pages(): void
    {
        $pdf = Pdf::loadView('reports.bottle_ledger_pdf', $this->buildSampleData(50));
        $pdf->setPaper('a4', 'landscape');
        $pdf->setOption([
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
            'chroot' => [public_path(), base_path(), storage_path()],
            'defaultFont' => 'Noto Sans',
        ]);

        $output = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $output);

        $dompdf = $pdf->getDomPDF();
        $this->assertGreaterThan(1, $dompdf->getCanvas()->get_page_count());
    }

    public function test_bottle_ledger_pdf_renders_dealer_and_supplier_qty_values_in_bold(): void
    {
        $data = $this->buildSampleData(1);
        $data['show_supplier_amounts'] = true;
        $html = view('reports.bottle_ledger_pdf', $data)->render();

        $this->assertStringContainsString('.table-panel td.col-qty {', $html);
        $this->assertMatchesRegularExpression('/\.stock-table td\.num\s*\{\s*text-align:\s*right;\s*font-weight:\s*bold;/', $html);
        $this->assertSame(6, substr_count($html, '<td class="col-qty">'));
        $this->assertStringContainsString('<td class="col-qty">10</td>', $html);
        $this->assertStringContainsString('<td class="col-qty">20</td>', $html);
        $this->assertStringContainsString('<td>1,000</td>', $html);
        $this->assertStringContainsString('<td>1,800</td>', $html);

        $pdf = Pdf::loadView('reports.bottle_ledger_pdf', $data);
        $pdf->setPaper('a4', 'landscape');
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_others_statement_pdf_renders_qty_values_in_bold(): void
    {
        $data = [
            'company_name' => 'Marina Aqua',
            'company_logo' => null,
            'month_name' => 'December 2026',
            'total_bottle_count' => 45,
            'grand_total_amount' => 4500,
            'show_decimals' => false,
            'statement' => [
                [
                    'formatted_date' => '01-12-2026',
                    'day_name' => 'Tue',
                    'bottle_count' => 45,
                    'amount' => 4500,
                ],
            ],
        ];

        $html = view('reports.bottle_others_statement_pdf', $data)->render();

        $this->assertStringContainsString('.col-qty {', $html);
        $this->assertStringContainsString('<td class="text-right col-qty">45</td>', $html);
        $this->assertStringContainsString('<td class="text-right">₹4,500</td>', $html);

        $pdf = Pdf::loadView('reports.bottle_others_statement_pdf', $data);
        $pdf->setPaper('a4', 'portrait');
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_damaged_products_pdf_renders_qty_values_in_bold(): void
    {
        $entry = (object) [
            'damage_no' => 'DMG-2026-001',
            'damage_date' => '2026-12-16',
            'product_name' => '20L Can',
            'variant' => 'Standard',
            'quantity' => 12,
            'unit' => 'Can',
            'reason' => 'Cracked',
            'remarks' => 'Transit damage',
        ];

        $data = [
            'settings' => (object) ['company_name' => 'Marina Aqua'],
            'filters' => ['start_date' => '2026-12-01', 'end_date' => '2026-12-31'],
            'generatedAt' => '16-12-2026 16:00',
            'entries' => [$entry],
            'totalQuantity' => 12,
        ];

        $html = view('reports.damaged_products_pdf', $data)->render();

        $this->assertStringContainsString('<td class="text-right" style="font-weight: bold; color: #b91c1c;">12</td>', $html);
        $this->assertStringContainsString('<tr class="totals-row">', $html);

        $pdf = Pdf::loadView('reports.damaged_products_pdf', $data);
        $pdf->setPaper('a4', 'portrait');
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }
}
