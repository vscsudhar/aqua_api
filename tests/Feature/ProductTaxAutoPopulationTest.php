<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Dealer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductTaxAutoPopulationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;
    protected Company $companyB;
    protected User $userA;
    protected User $userB;
    protected Dealer $dealerA;
    protected ProductCategory $categoryA;
    protected Unit $unitA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = Company::create([
            'name' => 'Company A Aqua',
            'company_code' => 'COA',
            'status' => 'active',
        ]);

        $this->companyB = Company::create([
            'name' => 'Company B Aqua',
            'company_code' => 'COB',
            'status' => 'active',
        ]);

        CompanySetting::create([
            'company_id' => $this->companyA->id,
            'company_name' => 'Company A Aqua',
            'invoice_prefix' => 'COA-',
            'default_tax_rate' => 18.00,
            'state_code' => '33',
        ]);

        CompanySetting::create([
            'company_id' => $this->companyB->id,
            'company_name' => 'Company B Aqua',
            'invoice_prefix' => 'COB-',
            'default_tax_rate' => 18.00,
            'state_code' => '33',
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

        $this->dealerA = Dealer::create([
            'company_id' => $this->companyA->id,
            'name' => 'Dealer A',
            'code' => 'DLRA-01',
            'phone' => '9876543210',
            'status' => 'active',
        ]);

        $this->categoryA = ProductCategory::create([
            'company_id' => $this->companyA->id,
            'name' => 'Beverages',
            'code' => 'BEV',
            'is_active' => true,
        ]);

        $this->unitA = Unit::create([
            'company_id' => $this->companyA->id,
            'name' => 'Can',
            'code' => 'CAN',
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->userA);
    }

    protected function createProductForCompany(Company $company, ProductCategory $cat, Unit $unit, string $sku, float $taxRate, float $price = 100.0): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'category_id' => $cat->id,
            'unit_id' => $unit->id,
            'name' => "Product {$sku}",
            'sku' => $sku,
            'product_type' => 'normal',
            'unit' => $unit->name,
            'default_price' => $price,
            'tax_rate' => $taxRate,
            'is_active' => true,
        ]);
    }

    public function test_product_selection_api_returns_configured_tax_rates_and_gst_split(): void
    {
        $rates = [
            ['sku' => 'TAX-5', 'tax' => 5.0, 'half' => 2.5],
            ['sku' => 'TAX-12', 'tax' => 12.0, 'half' => 6.0],
            ['sku' => 'TAX-18', 'tax' => 18.0, 'half' => 9.0],
            ['sku' => 'TAX-28', 'tax' => 28.0, 'half' => 14.0],
            ['sku' => 'TAX-0', 'tax' => 0.0, 'half' => 0.0],
            ['sku' => 'TAX-DEC', 'tax' => 5.5, 'half' => 2.75],
        ];

        $products = [];
        foreach ($rates as $r) {
            $products[$r['sku']] = $this->createProductForCompany(
                $this->companyA,
                $this->categoryA,
                $this->unitA,
                $r['sku'],
                $r['tax']
            );
        }

        $res = $this->getJson('/api/v1/products?all=true&is_active=true')->assertStatus(200);
        $items = collect($res->json('data'))->keyBy('sku');

        foreach ($rates as $r) {
            $item = $items->get($r['sku']);
            $this->assertNotNull($item, "Missing product {$r['sku']}");
            $this->assertEquals($r['tax'], (float) $item['tax_rate']);
            $this->assertEquals($r['half'], (float) $item['cgst_rate']);
            $this->assertEquals($r['half'], (float) $item['sgst_rate']);
            $this->assertEquals($r['tax'], (float) $item['igst_rate']);
        }

        // Update tax rate in Product Catalog and verify newly selected product returns updated tax
        $target = $products['TAX-5'];
        $this->putJson("/api/v1/products/{$target->id}", [
            'name' => $target->name,
            'sku' => $target->sku,
            'category_id' => $this->categoryA->id,
            'unit_id' => $this->unitA->id,
            'default_price' => 100.0,
            'tax_rate' => 12.0,
        ])->assertStatus(200);

        $showRes = $this->getJson("/api/v1/products/{$target->id}")->assertStatus(200);
        $this->assertEquals(12.0, (float) $showRes->json('data.tax_rate'));
        $this->assertEquals(6.0, (float) $showRes->json('data.cgst_rate'));
        $this->assertEquals(6.0, (float) $showRes->json('data.sgst_rate'));
    }

    public function test_intrastate_invoice_splits_product_gst_into_cgst_and_sgst_for_multiple_rates(): void
    {
        $p5 = $this->createProductForCompany($this->companyA, $this->categoryA, $this->unitA, 'P5', 5.0, 100.0);
        $p12 = $this->createProductForCompany($this->companyA, $this->categoryA, $this->unitA, 'P12', 12.0, 100.0);
        $p18 = $this->createProductForCompany($this->companyA, $this->categoryA, $this->unitA, 'P18', 18.0, 1000.0);
        $p28 = $this->createProductForCompany($this->companyA, $this->categoryA, $this->unitA, 'P28', 28.0, 100.0);
        $p0 = $this->createProductForCompany($this->companyA, $this->categoryA, $this->unitA, 'P0', 0.0, 100.0);

        // Omit item-level tax rates so backend auto-populates from each Product Catalog record
        $res = $this->postJson('/api/v1/invoices', [
            'customer_type' => 'dealer',
            'dealer_id' => $this->dealerA->id,
            'customer_name' => $this->dealerA->name,
            'invoice_type' => 'with_gst',
            'is_interstate' => false,
            'place_of_supply' => '33-Tamil Nadu',
            'invoice_date' => '2026-12-01',
            'items' => [
                ['product_id' => $p5->id, 'item_description' => $p5->name, 'quantity' => 1, 'unit_price' => 100.0],
                ['product_id' => $p12->id, 'item_description' => $p12->name, 'quantity' => 1, 'unit_price' => 100.0],
                ['product_id' => $p18->id, 'item_description' => $p18->name, 'quantity' => 1, 'unit_price' => 1000.0],
                ['product_id' => $p28->id, 'item_description' => $p28->name, 'quantity' => 1, 'unit_price' => 100.0],
                ['product_id' => $p0->id, 'item_description' => $p0->name, 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ])->assertStatus(201);

        $data = $res->json('data');
        $items = collect($data['items'])->keyBy('product_id');

        // P5: 2.5% CGST (2.50) + 2.5% SGST (2.50) = 5.00
        $this->assertEquals(2.5, (float) $items[$p5->id]['cgst_rate']);
        $this->assertEquals(2.5, (float) $items[$p5->id]['sgst_rate']);
        $this->assertEquals(0.0, (float) $items[$p5->id]['igst_rate']);
        $this->assertEquals(2.50, (float) $items[$p5->id]['cgst_amount']);
        $this->assertEquals(2.50, (float) $items[$p5->id]['sgst_amount']);
        $this->assertEquals(105.00, (float) $items[$p5->id]['line_total']);

        // P12: 6% CGST (6.00) + 6% SGST (6.00) = 12.00
        $this->assertEquals(6.0, (float) $items[$p12->id]['cgst_rate']);
        $this->assertEquals(6.0, (float) $items[$p12->id]['sgst_rate']);
        $this->assertEquals(6.00, (float) $items[$p12->id]['cgst_amount']);
        $this->assertEquals(6.00, (float) $items[$p12->id]['sgst_amount']);

        // P18 (1000): 9% CGST (90.00) + 9% SGST (90.00) = 180.00 -> line_total 1180.00
        $this->assertEquals(9.0, (float) $items[$p18->id]['cgst_rate']);
        $this->assertEquals(9.0, (float) $items[$p18->id]['sgst_rate']);
        $this->assertEquals(90.00, (float) $items[$p18->id]['cgst_amount']);
        $this->assertEquals(90.00, (float) $items[$p18->id]['sgst_amount']);
        $this->assertEquals(1180.00, (float) $items[$p18->id]['line_total']);

        // P28: 14% CGST (14.00) + 14% SGST (14.00) = 28.00
        $this->assertEquals(14.0, (float) $items[$p28->id]['cgst_rate']);
        $this->assertEquals(14.0, (float) $items[$p28->id]['sgst_rate']);
        $this->assertEquals(14.00, (float) $items[$p28->id]['cgst_amount']);
        $this->assertEquals(14.00, (float) $items[$p28->id]['sgst_amount']);

        // P0: 0%
        $this->assertEquals(0.0, (float) $items[$p0->id]['cgst_rate']);
        $this->assertEquals(0.0, (float) $items[$p0->id]['sgst_rate']);
        $this->assertEquals(100.00, (float) $items[$p0->id]['line_total']);

        // Totals: subtotal 1400, cgst 112.50, sgst 112.50, igst 0, tax_total 225.00, grand_total 1625.00
        $this->assertEquals(1400.00, (float) $data['taxable_amount']);
        $this->assertEquals(112.50, (float) $data['cgst_amount']);
        $this->assertEquals(112.50, (float) $data['sgst_amount']);
        $this->assertEquals(0.00, (float) $data['igst_amount']);
        $this->assertEquals(225.00, (float) $data['tax_total']);
        $this->assertEquals(1625.00, (float) $data['grand_total']);
    }

    public function test_interstate_invoice_applies_igst_only_and_never_cgst_sgst(): void
    {
        $p18 = $this->createProductForCompany($this->companyA, $this->categoryA, $this->unitA, 'P18-IGST', 18.0, 1000.0);

        $res = $this->postJson('/api/v1/invoices', [
            'customer_type' => 'dealer',
            'dealer_id' => $this->dealerA->id,
            'customer_name' => $this->dealerA->name,
            'invoice_type' => 'with_gst',
            'is_interstate' => true,
            'place_of_supply' => '29-Karnataka',
            'invoice_date' => '2026-12-01',
            'items' => [
                [
                    'product_id' => $p18->id,
                    'item_description' => $p18->name,
                    'quantity' => 1,
                    'unit_price' => 1000.0,
                    // Even if client mistakenly sends cgst/sgst, interstate must apply IGST only
                    'cgst_rate' => 9.0,
                    'sgst_rate' => 9.0,
                ],
            ],
        ])->assertStatus(201);

        $data = $res->json('data');
        $item = $data['items'][0];

        $this->assertEquals(0.0, (float) $item['cgst_rate']);
        $this->assertEquals(0.0, (float) $item['sgst_rate']);
        $this->assertEquals(18.0, (float) $item['igst_rate']);
        $this->assertEquals(0.00, (float) $item['cgst_amount']);
        $this->assertEquals(0.00, (float) $item['sgst_amount']);
        $this->assertEquals(180.00, (float) $item['igst_amount']);
        $this->assertEquals(1180.00, (float) $item['line_total']);

        $this->assertEquals(0.00, (float) $data['cgst_amount']);
        $this->assertEquals(0.00, (float) $data['sgst_amount']);
        $this->assertEquals(180.00, (float) $data['igst_amount']);
        $this->assertEquals(1180.00, (float) $data['grand_total']);
    }

    public function test_company_isolation_prevents_accessing_other_company_product_tax_and_draft_edit_preserves_manual_rate(): void
    {
        $catB = ProductCategory::create([
            'company_id' => $this->companyB->id,
            'name' => 'Cat B',
            'code' => 'CB',
            'is_active' => true,
        ]);
        $unitB = Unit::create([
            'company_id' => $this->companyB->id,
            'name' => 'Box',
            'code' => 'BOX',
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->userB);
        $productB = $this->createProductForCompany($this->companyB, $catB, $unitB, 'COMP-B-28', 28.0, 500.0);
        Sanctum::actingAs($this->userA);

        // Company A cannot see Company B's product in list or detail
        $listRes = $this->getJson('/api/v1/products?all=true')->assertStatus(200);
        $ids = collect($listRes->json('data'))->pluck('id')->all();
        $this->assertNotContains($productB->id, $ids);

        $this->getJson("/api/v1/products/{$productB->id}")->assertStatus(404);

        // Draft invoice edit preserves manually edited tax rate
        $p18 = $this->createProductForCompany($this->companyA, $this->categoryA, $this->unitA, 'P18-EDIT', 18.0, 1000.0);

        $createRes = $this->postJson('/api/v1/invoices', [
            'customer_type' => 'dealer',
            'dealer_id' => $this->dealerA->id,
            'customer_name' => $this->dealerA->name,
            'invoice_type' => 'with_gst',
            'is_interstate' => false,
            'invoice_date' => '2026-12-01',
            'status' => 'draft',
            'items' => [
                ['product_id' => $p18->id, 'item_description' => $p18->name, 'quantity' => 1, 'unit_price' => 1000.0],
            ],
        ])->assertStatus(201);

        $invoiceId = $createRes->json('data.id');
        $this->assertEquals(18.0, (float) $createRes->json('data.items.0.tax_rate'));

        // Manually override tax rate to 12% (6% CGST + 6% SGST) on draft update
        $updateRes = $this->putJson("/api/v1/invoices/{$invoiceId}", [
            'invoice_type' => 'with_gst',
            'is_interstate' => false,
            'items' => [
                [
                    'product_id' => $p18->id,
                    'item_description' => $p18->name,
                    'quantity' => 1,
                    'unit_price' => 1000.0,
                    'cgst_rate' => 6.0,
                    'sgst_rate' => 6.0,
                ],
            ],
        ])->assertStatus(200);

        $this->assertEquals(12.0, (float) $updateRes->json('data.items.0.tax_rate'));
        $this->assertEquals(60.00, (float) $updateRes->json('data.cgst_amount'));
        $this->assertEquals(60.00, (float) $updateRes->json('data.sgst_amount'));
        $this->assertEquals(1120.00, (float) $updateRes->json('data.grand_total'));
    }
}
