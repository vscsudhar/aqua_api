<?php

namespace Tests\Feature;

use App\Models\BottleOtherEntry;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Dealer;
use App\Models\DealerLedgerEntry;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use App\Services\BottleLedgerService;
use App\Services\DealerLedgerReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DailyCollectionExtraAmountTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected User $user;
    protected Dealer $dealer;
    protected Product $refillProduct;
    protected Product $bottleProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'Marina Aqua Collection Co',
            'company_code' => 'COL-CO',
            'status' => 'active',
        ]);

        CompanySetting::create([
            'company_id' => $this->company->id,
            'company_name' => 'Marina Aqua Collection Co',
            'invoice_prefix' => 'COL-',
            'default_tax_rate' => 18.00,
        ]);

        $this->user = User::factory()->create([
            'company_id' => $this->company->id,
            'role' => 'admin',
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->user);

        $this->dealer = Dealer::create([
            'company_id' => $this->company->id,
            'name' => 'Test Refill Dealer',
            'code' => 'DLR-COL-01',
            'phone' => '9876543210',
            'opening_balance' => 0.00,
            'status' => 'active',
            'is_active' => true,
        ]);

        $cat = ProductCategory::create([
            'company_id' => $this->company->id,
            'name' => 'Water',
            'code' => 'WTR',
            'is_active' => true,
        ]);

        $unit = Unit::create([
            'company_id' => $this->company->id,
            'name' => 'Nos',
            'code' => 'NOS',
            'is_active' => true,
        ]);

        $this->refillProduct = Product::create([
            'company_id' => $this->company->id,
            'category_id' => $cat->id,
            'unit_id' => $unit->id,
            'name' => '20 Litre Refill',
            'sku' => '20L-REFILL',
            'product_type' => 'refill',
            'unit' => 'Nos',
            'default_price' => 25.00,
            'tax_rate' => 0.00,
            'is_active' => true,
        ]);

        $this->bottleProduct = Product::create([
            'company_id' => $this->company->id,
            'category_id' => $cat->id,
            'unit_id' => $unit->id,
            'name' => '1L Bottle Box',
            'sku' => '1L-BOTTLE',
            'product_type' => 'normal',
            'unit' => 'Box',
            'default_price' => 100.00,
            'tax_rate' => 0.00,
            'is_active' => true,
        ]);
    }

    public function test_filling_extra_amount_is_recorded_in_dealer_ledger_and_p1_p2_closing_balance(): void
    {
        // Filling: 10 Nos @ 25 = 250, Collected: 255, Extra: 5 -> Filling (Dealer Ledger)
        $res = $this->postJson('/api/v1/supplies', [
            'dealer_id' => $this->dealer->id,
            'supply_date' => '2026-12-05',
            'items' => [
                [
                    'product_id' => $this->refillProduct->id,
                    'quantity' => 10,
                    'unit' => 'Nos',
                    'custom_price' => 25.00,
                ],
            ],
            'payment_amount' => 255.00,
            'payment_method' => 'cash',
            'payment_date' => '2026-12-05',
            'include_in_ledger_amount' => true,
            'extra_amount' => 5.00,
            'extra_amount_category' => 'filling',
            'confirm_extra_adjustment' => true,
        ])->assertStatus(201);

        $data = $res->json('data');
        $this->assertEquals(250.00, (float) $data['total_amount']);
        $this->assertEquals(255.00, (float) $data['collected_amount']);
        $this->assertEquals(5.00, (float) $data['extra_amount']);
        $this->assertEquals('filling', $data['extra_amount_category']);
        $this->assertEquals('added', $data['ledger_adjustment_status']);
        $this->assertEquals(0.00, (float) $data['outstanding_amount']);

        // Dealer Ledger entries: 250 supply debit, 250 payment credit, 5 adjustment credit
        $this->assertEquals(250.00, (float) DealerLedgerEntry::where('dealer_id', $this->dealer->id)->where('entry_type', 'payment')->sum('credit'));
        $this->assertEquals(5.00, (float) DealerLedgerEntry::where('dealer_id', $this->dealer->id)->where('entry_type', 'adjustment')->sum('credit'));
        $this->assertEquals(0, BottleOtherEntry::count());

        // P1/P2 Filling & Closing Balance in DealerLedgerReportService
        $report = app(DealerLedgerReportService::class)->generateMonthlyLedger(2026, 12, [$this->dealer->id], $this->refillProduct->id);
        $p1Dealer = $report['period1_summary']['dealers'][$this->dealer->id];
        $this->assertEquals(250.00, (float) $p1Dealer['total_filling']);
        $this->assertEquals(255.00, (float) $p1Dealer['total_payments']);
        $this->assertEquals(-5.00, (float) $p1Dealer['closing_balance']);

        // Daily Collection outstanding reflects full 255 reduction
        $this->assertEquals(-5.00, $this->dealer->fresh()->calculateOutstandingBalance());
    }

    public function test_bottle_extra_amount_routes_to_bottle_ledger_only_and_not_dealer_ledger(): void
    {
        $res = $this->postJson('/api/v1/supplies', [
            'dealer_id' => $this->dealer->id,
            'supply_date' => '2026-12-06',
            'items' => [
                [
                    'product_id' => $this->refillProduct->id,
                    'quantity' => 10,
                    'unit' => 'Nos',
                    'custom_price' => 25.00,
                ],
            ],
            'payment_amount' => 255.00,
            'payment_method' => 'cash',
            'payment_date' => '2026-12-06',
            'include_in_ledger_amount' => true,
            'extra_amount' => 5.00,
            'extra_amount_category' => 'bottle',
            'bottle_product_id' => $this->bottleProduct->id,
            'confirm_extra_adjustment' => true,
        ])->assertStatus(201);

        $this->assertEquals('bottle', $res->json('data.extra_amount_category'));
        $this->assertEquals('added', $res->json('data.ledger_adjustment_status'));

        // Dealer Ledger gets ONLY 250 (no adjustment)
        $this->assertEquals(250.00, (float) DealerLedgerEntry::where('dealer_id', $this->dealer->id)->where('entry_type', 'payment')->sum('credit'));
        $this->assertEquals(0.00, (float) DealerLedgerEntry::where('dealer_id', $this->dealer->id)->where('entry_type', 'adjustment')->sum('credit'));

        // Bottle Ledger gets +5 via BottleOtherEntry
        $this->assertEquals(1, BottleOtherEntry::count());
        $this->assertEquals(5.00, (float) BottleOtherEntry::first()->total_amount);
        $bottleLedger = app(BottleLedgerService::class)->getMonthlyLedger($this->company->id, 2026, 12);
        $this->assertEquals(5.00, (float) $bottleLedger['dealer_table']['grand_total']);

        // P1/P2 Dealer Ledger reflects 250 payments & 0 closing balance
        $report = app(DealerLedgerReportService::class)->generateMonthlyLedger(2026, 12, [$this->dealer->id], $this->refillProduct->id);
        $p1Dealer = $report['period1_summary']['dealers'][$this->dealer->id];
        $this->assertEquals(250.00, (float) $p1Dealer['total_payments']);
        $this->assertEquals(0.00, (float) $p1Dealer['closing_balance']);
    }

    public function test_others_extra_amount_reduces_outstanding_only_without_dealer_or_bottle_ledger(): void
    {
        $res = $this->postJson('/api/v1/supplies', [
            'dealer_id' => $this->dealer->id,
            'supply_date' => '2026-12-07',
            'items' => [
                [
                    'product_id' => $this->refillProduct->id,
                    'quantity' => 10,
                    'unit' => 'Nos',
                    'custom_price' => 25.00,
                ],
            ],
            'payment_amount' => 255.00,
            'payment_method' => 'cash',
            'payment_date' => '2026-12-07',
            'include_in_ledger_amount' => true,
            'extra_amount' => 5.00,
            'extra_amount_category' => 'others',
            'confirm_extra_adjustment' => true,
        ])->assertStatus(201);

        $this->assertEquals('others', $res->json('data.extra_amount_category'));
        $this->assertEquals('added', $res->json('data.ledger_adjustment_status'));

        // No extra Dealer Ledger entry and no Bottle Ledger entry
        $this->assertEquals(250.00, (float) DealerLedgerEntry::where('dealer_id', $this->dealer->id)->where('entry_type', 'payment')->sum('credit'));
        $this->assertEquals(0.00, (float) DealerLedgerEntry::where('dealer_id', $this->dealer->id)->where('entry_type', 'adjustment')->sum('credit'));
        $this->assertEquals(0, BottleOtherEntry::count());

        // Daily Collection Outstanding reduces by full 255 (-5.00)
        $this->assertEquals(-5.00, $this->dealer->fresh()->calculateOutstandingBalance());

        // P1/P2 Dealer Ledger reflects 250 payments & 0 closing balance
        $report = app(DealerLedgerReportService::class)->generateMonthlyLedger(2026, 12, [$this->dealer->id], $this->refillProduct->id);
        $p1Dealer = $report['period1_summary']['dealers'][$this->dealer->id];
        $this->assertEquals(250.00, (float) $p1Dealer['total_payments']);
        $this->assertEquals(0.00, (float) $p1Dealer['closing_balance']);
    }

    public function test_exact_and_less_amounts_and_repeated_confirmation_idempotency(): void
    {
        // Exact amount: 250 supply, 250 collected -> no extra adjustment
        $exactRes = $this->postJson('/api/v1/supplies', [
            'dealer_id' => $this->dealer->id,
            'supply_date' => '2026-12-08',
            'items' => [
                ['product_id' => $this->refillProduct->id, 'quantity' => 10, 'unit' => 'Nos', 'custom_price' => 25.00],
            ],
            'payment_amount' => 250.00,
            'payment_method' => 'cash',
        ])->assertStatus(201);
        $this->assertEquals(0.00, (float) $exactRes->json('data.extra_amount'));
        $this->assertEquals('none', $exactRes->json('data.ledger_adjustment_status'));

        // Less amount: 250 supply, 240 collected -> 10 outstanding
        $lessRes = $this->postJson('/api/v1/supplies', [
            'dealer_id' => $this->dealer->id,
            'supply_date' => '2026-12-09',
            'items' => [
                ['product_id' => $this->refillProduct->id, 'quantity' => 10, 'unit' => 'Nos', 'custom_price' => 25.00],
            ],
            'payment_amount' => 240.00,
            'payment_method' => 'cash',
        ])->assertStatus(201);
        $this->assertEquals(0.00, (float) $lessRes->json('data.extra_amount'));
        $this->assertEquals(10.00, (float) $lessRes->json('data.outstanding_amount'));
        $this->assertEquals('partially_paid', $lessRes->json('data.payment_status'));

        // Pending extra amount + repeated confirmation (must record ₹5 only ONCE)
        $pendingSupplyRes = $this->postJson('/api/v1/supplies', [
            'dealer_id' => $this->dealer->id,
            'supply_date' => '2026-12-18', // P2 period
            'items' => [
                ['product_id' => $this->refillProduct->id, 'quantity' => 10, 'unit' => 'Nos', 'custom_price' => 25.00],
            ],
            'payment_amount' => 255.00,
            'payment_method' => 'cash',
            'extra_amount' => 5.00,
            'extra_amount_category' => 'filling',
            'confirm_extra_adjustment' => false,
        ])->assertStatus(201);

        $paymentId = $pendingSupplyRes->json('data.payments.0.id');
        $this->assertEquals('pending', $pendingSupplyRes->json('data.ledger_adjustment_status'));

        // First confirmation
        $this->postJson("/api/v1/payments/{$paymentId}/confirm-extra-adjustment", [
            'extra_amount_category' => 'filling',
        ])->assertStatus(200)->assertJsonPath('data.ledger_adjustment_status', 'added');

        // Second (duplicate) confirmation
        $this->postJson("/api/v1/payments/{$paymentId}/confirm-extra-adjustment", [
            'extra_amount_category' => 'filling',
        ])->assertStatus(200)->assertJsonPath('data.ledger_adjustment_status', 'added');

        // Verify only ONE adjustment entry of ₹5 exists
        $this->assertEquals(1, DealerLedgerEntry::where('dealer_id', $this->dealer->id)->where('entry_type', 'adjustment')->count());
        $this->assertEquals(5.00, (float) DealerLedgerEntry::where('dealer_id', $this->dealer->id)->where('entry_type', 'adjustment')->sum('credit'));

        // Verify P2 period reflects 255 payment for 2026-12-18 and historical P1 (240 + 250 = 490) remains intact
        $report = app(DealerLedgerReportService::class)->generateMonthlyLedger(2026, 12, [$this->dealer->id], $this->refillProduct->id);
        $this->assertEquals(490.00, (float) $report['period1_summary']['dealers'][$this->dealer->id]['total_payments']);
        $this->assertEquals(255.00, (float) $report['period2_summary']['dealers'][$this->dealer->id]['total_payments']);
    }
}
