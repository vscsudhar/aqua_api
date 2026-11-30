<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Dealer;
use App\Models\DealerPayment;
use App\Models\DealerSupply;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use App\Services\DailyCollectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DealerOutstandingConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;
    protected Company $companyB;
    protected User $userA;
    protected User $userB;
    protected Product $productA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = Company::create([
            'name' => 'Aqua Co A',
            'company_code' => 'CONS-A',
            'status' => 'active',
        ]);

        $this->companyB = Company::create([
            'name' => 'Aqua Co B',
            'company_code' => 'CONS-B',
            'status' => 'active',
        ]);

        $this->userA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->userB = User::factory()->create([
            'company_id' => $this->companyB->id,
            'role' => 'admin',
            'is_active' => true,
        ]);

        $cat = ProductCategory::create([
            'company_id' => $this->companyA->id,
            'name' => 'Water',
            'code' => 'WAT',
            'is_active' => true,
        ]);

        $unit = Unit::create([
            'company_id' => $this->companyA->id,
            'name' => 'Can',
            'code' => 'CAN',
            'is_active' => true,
        ]);

        $this->productA = Product::create([
            'company_id' => $this->companyA->id,
            'category_id' => $cat->id,
            'unit_id' => $unit->id,
            'name' => '20L Can',
            'sku' => '20L-C',
            'default_price' => 40.00,
            'is_active' => true,
        ]);
    }

    public function test_dashboard_and_dealers_rates_totals_match_across_pagination_and_transactions(): void
    {
        Sanctum::actingAs($this->userA);
        $collectionService = app(DailyCollectionService::class);

        // Create 18 active dealers (> 15 per_page) with opening balances
        $dealers = [];
        for ($i = 1; $i <= 18; $i++) {
            $dealers[] = Dealer::create([
                'company_id' => $this->companyA->id,
                'name' => sprintf('Dealer %02d', $i),
                'code' => sprintf('D-%02d', $i),
                'opening_balance' => 1000.00, // 18 * 1000 = 18,000
                'is_active' => true,
            ]);
        }

        // Create 1 inactive dealer (must be excluded from active outstanding summary)
        Dealer::create([
            'company_id' => $this->companyA->id,
            'name' => 'Inactive Dealer',
            'code' => 'D-INACT',
            'opening_balance' => 5000.00,
            'is_active' => false,
        ]);

        // Create Company B dealer under userB (must be isolated from Company A)
        Sanctum::actingAs($this->userB);
        Dealer::create([
            'company_id' => $this->companyB->id,
            'name' => 'Company B Dealer',
            'code' => 'DB-01',
            'opening_balance' => 9999.00,
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->userA);

        // Supply on dealer #1 (Page 1) and dealer #18 (Page 2)
        $supply1 = $collectionService->createSupply([
            'dealer_id' => $dealers[0]->id,
            'supply_date' => '2026-11-30',
            'items' => [
                ['product_id' => $this->productA->id, 'quantity' => 10, 'unit_price' => 40.00], // +400
            ],
        ], $this->userA);

        $supply18 = $collectionService->createSupply([
            'dealer_id' => $dealers[17]->id,
            'supply_date' => '2026-11-30',
            'items' => [
                ['product_id' => $this->productA->id, 'quantity' => 25, 'unit_price' => 40.00], // +1000
            ],
        ], $this->userA);

        // Multiple collections on dealer #18
        $pay1 = $collectionService->recordPayment([
            'dealer_id' => $dealers[17]->id,
            'payment_date' => '2026-11-30',
            'amount' => 300.00,
            'payment_mode' => 'cash',
        ], $this->userA);

        $pay2 = $collectionService->recordPayment([
            'dealer_id' => $dealers[17]->id,
            'payment_date' => '2026-11-30',
            'amount' => 200.00,
            'payment_mode' => 'upi',
        ], $this->userA);

        // Expected total = 18,000 + 400 + 1000 - 300 - 200 = 18,900.00
        $dashRes = $this->getJson('/api/v1/dashboard/summary')->assertStatus(200);
        $dealersRes = $this->getJson('/api/v1/dealers?page=1&per_page=15')->assertStatus(200);

        $this->assertEquals(18900.00, (float) $dashRes->json('data.metrics.total_outstanding_dealer_balance'));
        $this->assertEquals(18900.00, (float) $dealersRes->json('summary.total_outstanding_balance'));
        $this->assertEquals(
            (float) $dashRes->json('data.metrics.total_outstanding_dealer_balance'),
            (float) $dealersRes->json('summary.total_outstanding_balance')
        );

        // Delete 1 payment (soft delete): expected = 18,900 + 200 = 19,100.00
        $collectionService->deletePayment($pay2, $this->userA);
        $this->assertSoftDeleted('dealer_payments', ['id' => $pay2->id]);

        $dashAfterPayDel = $this->getJson('/api/v1/dashboard/summary')->assertStatus(200);
        $dealersAfterPayDel = $this->getJson('/api/v1/dealers?page=1&per_page=15')->assertStatus(200);
        $this->assertEquals(19100.00, (float) $dashAfterPayDel->json('data.metrics.total_outstanding_dealer_balance'));
        $this->assertEquals(19100.00, (float) $dealersAfterPayDel->json('summary.total_outstanding_balance'));

        // Delete supply1 (soft delete): expected = 19,100 - 400 = 18,700.00
        $collectionService->deleteSupply($supply1, $this->userA);
        $this->assertSoftDeleted('dealer_supplies', ['id' => $supply1->id]);

        $dashAfterSupDel = $this->getJson('/api/v1/dashboard/summary')->assertStatus(200);
        $dealersAfterSupDel = $this->getJson('/api/v1/dealers?page=1&per_page=15')->assertStatus(200);
        $this->assertEquals(18700.00, (float) $dashAfterSupDel->json('data.metrics.total_outstanding_dealer_balance'));
        $this->assertEquals(18700.00, (float) $dealersAfterSupDel->json('summary.total_outstanding_balance'));

        // Company B isolation check
        Sanctum::actingAs($this->userB);
        $dashB = $this->getJson('/api/v1/dashboard/summary')->assertStatus(200);
        $dealersB = $this->getJson('/api/v1/dealers?page=1&per_page=15')->assertStatus(200);
        $this->assertEquals(9999.00, (float) $dashB->json('data.metrics.total_outstanding_dealer_balance'));
        $this->assertEquals(9999.00, (float) $dealersB->json('summary.total_outstanding_balance'));
    }
}
