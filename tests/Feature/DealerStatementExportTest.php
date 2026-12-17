<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\DealerLedgerEntry;
use App\Models\DealerPayment;
use App\Models\DealerSupply;
use App\Models\DealerSupplyItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class DealerStatementExportTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Dealer $dealer;

    protected Dealer $otherDealer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);
        $this->actingAs($this->user, 'sanctum');

        $this->dealer = Dealer::create([
            'company_id' => $this->user->company_id,
            'name' => 'Alpha Aqua Traders',
            'code' => 'DLR-ALPHA',
            'phone' => '9876543210',
            'opening_balance' => 1000.00,
            'is_active' => true,
        ]);

        $this->otherDealer = Dealer::create([
            'company_id' => $this->user->company_id,
            'name' => 'Beta Water Supply',
            'code' => 'DLR-BETA',
            'phone' => '9123456789',
            'opening_balance' => 500.00,
            'is_active' => true,
        ]);

        $category = ProductCategory::create([
            'company_id' => $this->user->company_id,
            'name' => 'Water Cans',
            'code' => 'CANS',
            'is_active' => true,
        ]);

        $refillProduct = Product::create([
            'company_id' => $this->user->company_id,
            'category_id' => $category->id,
            'name' => '20L Refill Can',
            'sku' => 'REF-20L',
            'product_type' => 'refill',
            'unit' => 'Can',
            'default_price' => 30.00,
            'is_active' => true,
        ]);

        // Prior entry before 2026-12-01
        DealerLedgerEntry::create([
            'dealer_id' => $this->dealer->id,
            'entry_date' => '2026-11-28',
            'entry_type' => 'supply',
            'reference_no' => 'SUP-100',
            'debit' => 500.00,
            'credit' => 0.00,
            'balance' => 1500.00,
            'narration' => 'Nov supply',
        ]);

        // In-range supply + ledger entry on 2026-12-01
        $supply = DealerSupply::create([
            'company_id' => $this->user->company_id,
            'dealer_id' => $this->dealer->id,
            'supply_no' => 'DS-20261201-0001',
            'supply_date' => '2026-12-01',
            'status' => 'delivered',
            'subtotal' => 300.00,
            'total_amount' => 300.00,
            'paid_amount' => 0.00,
            'outstanding_amount' => 300.00,
            'created_by' => $this->user->id,
        ]);
        DealerSupplyItem::create([
            'supply_id' => $supply->id,
            'product_id' => $refillProduct->id,
            'quantity' => 10,
            'unit' => 'Can',
            'unit_price' => 30.00,
            'line_total' => 300.00,
        ]);

        DealerLedgerEntry::create([
            'dealer_id' => $this->dealer->id,
            'entry_date' => '2026-12-01',
            'entry_type' => 'supply',
            'reference_no' => 'SUP-101',
            'debit' => 300.00,
            'credit' => 0.00,
            'balance' => 1800.00,
            'narration' => 'Dec 1 supply',
        ]);

        // In-range payment on 2026-12-02
        DealerPayment::create([
            'company_id' => $this->user->company_id,
            'dealer_id' => $this->dealer->id,
            'payment_no' => 'PAY-20261202-0001',
            'payment_date' => '2026-12-02',
            'amount' => 250.00,
            'payment_mode' => 'cash',
            'status' => 'completed',
            'created_by' => $this->user->id,
        ]);

        DealerLedgerEntry::create([
            'dealer_id' => $this->dealer->id,
            'entry_date' => '2026-12-02',
            'entry_type' => 'payment',
            'reference_no' => 'PAY-101',
            'debit' => 0.00,
            'credit' => 250.00,
            'balance' => 1550.00,
            'narration' => 'Dec 2 payment',
        ]);

        // Out-of-range entry on 2026-12-10
        DealerLedgerEntry::create([
            'dealer_id' => $this->dealer->id,
            'entry_date' => '2026-12-10',
            'entry_type' => 'supply',
            'reference_no' => 'SUP-102',
            'debit' => 999.00,
            'credit' => 0.00,
            'balance' => 2549.00,
            'narration' => 'Dec 10 out of range',
        ]);

        // Other dealer entry on 2026-12-01 (must not leak)
        DealerLedgerEntry::create([
            'dealer_id' => $this->otherDealer->id,
            'entry_date' => '2026-12-01',
            'entry_type' => 'supply',
            'reference_no' => 'BETA-999',
            'debit' => 777.00,
            'credit' => 0.00,
            'balance' => 1277.00,
            'narration' => 'Beta supply',
        ]);
    }

    public function test_statement_pdf_export_respects_date_range_and_view_types(): void
    {
        foreach (['monthly', 'details'] as $viewType) {
            $response = $this->get("/api/v1/dealers/{$this->dealer->id}/statement/pdf?start_date=2026-12-01&end_date=2026-12-03&view_type={$viewType}");

            $response->assertStatus(200);
            $this->assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
    }

    public function test_statement_excel_export_matches_statement_data_for_monthly_and_details_views(): void
    {
        $statementJson = $this->getJson("/api/v1/dealers/{$this->dealer->id}/statement?start_date=2026-12-01&end_date=2026-12-03")
            ->assertStatus(200)
            ->json('data');

        // 1. Monthly view Excel
        $monthlyResponse = $this->get("/api/v1/dealers/{$this->dealer->id}/statement/excel?start_date=2026-12-01&end_date=2026-12-03&view_type=monthly");
        $monthlyResponse->assertStatus(200);
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $monthlyResponse->headers->get('Content-Type')
        );
        $this->assertStringContainsString(
            'Dealer_Monthly_Statement_DLR-ALPHA_20261201_20261203.xlsx',
            (string) $monthlyResponse->headers->get('Content-Disposition')
        );

        $tmpMonthly = tempnam(sys_get_temp_dir(), 'dlr_monthly_').'.xlsx';
        file_put_contents($tmpMonthly, $monthlyResponse->streamedContent());
        $spreadsheet = IOFactory::load($tmpMonthly);
        $sheetText = json_encode($spreadsheet->getActiveSheet()->toArray(), JSON_UNESCAPED_SLASHES);
        @unlink($tmpMonthly);

        $this->assertStringContainsString('Alpha Aqua Traders (DLR-ALPHA)', $sheetText);
        $this->assertStringContainsString('01/12/2026', $sheetText);
        $this->assertStringContainsString('02/12/2026', $sheetText);
        $this->assertStringNotContainsString('BETA-999', $sheetText);
        $this->assertSame(1500.0, (float) $statementJson['summary']['opening_balance']);
        $this->assertSame(1550.0, (float) $statementJson['summary']['closing_balance']);

        // 2. Details view Excel
        $detailsResponse = $this->get("/api/v1/dealers/{$this->dealer->id}/statement/excel?start_date=2026-12-01&end_date=2026-12-03&view_type=details");
        $detailsResponse->assertStatus(200);

        $tmpDetails = tempnam(sys_get_temp_dir(), 'dlr_details_').'.xlsx';
        file_put_contents($tmpDetails, $detailsResponse->streamedContent());
        $detailsSheet = IOFactory::load($tmpDetails)->getActiveSheet();
        $detailsText = json_encode($detailsSheet->toArray());
        @unlink($tmpDetails);

        $this->assertStringContainsString('SUP-101', $detailsText);
        $this->assertStringContainsString('PAY-101', $detailsText);
        $this->assertStringNotContainsString('SUP-102', $detailsText);
        $this->assertStringNotContainsString('BETA-999', $detailsText);
    }

    public function test_statement_pdf_and_excel_handle_empty_and_single_day_date_ranges_gracefully(): void
    {
        // Empty range (no records)
        $emptyPdf = $this->get("/api/v1/dealers/{$this->dealer->id}/statement/pdf?start_date=2026-01-01&end_date=2026-01-31&view_type=monthly");
        $emptyPdf->assertStatus(200);
        $this->assertStringStartsWith('%PDF-', $emptyPdf->getContent());

        $emptyExcel = $this->get("/api/v1/dealers/{$this->dealer->id}/statement/excel?start_date=2026-01-01&end_date=2026-01-31&view_type=monthly");
        $emptyExcel->assertStatus(200);

        $tmpEmpty = tempnam(sys_get_temp_dir(), 'dlr_empty_').'.xlsx';
        file_put_contents($tmpEmpty, $emptyExcel->streamedContent());
        $emptyText = json_encode(IOFactory::load($tmpEmpty)->getActiveSheet()->toArray());
        @unlink($tmpEmpty);

        $this->assertStringContainsString('No transactions recorded for the selected period.', $emptyText);

        // Single-day range
        $singleDayExcel = $this->get("/api/v1/dealers/{$this->dealer->id}/statement/excel?start_date=2026-12-01&end_date=2026-12-01&view_type=details");
        $singleDayExcel->assertStatus(200);

        $tmpSingle = tempnam(sys_get_temp_dir(), 'dlr_single_').'.xlsx';
        file_put_contents($tmpSingle, $singleDayExcel->streamedContent());
        $singleText = json_encode(IOFactory::load($tmpSingle)->getActiveSheet()->toArray());
        @unlink($tmpSingle);

        $this->assertStringContainsString('SUP-101', $singleText);
        $this->assertStringNotContainsString('PAY-101', $singleText);
    }

    public function test_statement_pdf_and_excel_reject_invalid_date_range(): void
    {
        $this->getJson("/api/v1/dealers/{$this->dealer->id}/statement/pdf?start_date=2026-12-10&end_date=2026-12-01")
            ->assertStatus(422);

        $this->getJson("/api/v1/dealers/{$this->dealer->id}/statement/excel?start_date=2026-12-10&end_date=2026-12-01")
            ->assertStatus(422);
    }
}
