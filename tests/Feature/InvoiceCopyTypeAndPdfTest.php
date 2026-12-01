<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Dealer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InvoiceCopyTypeAndPdfTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected User $user;
    protected Dealer $dealer;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'Marina Aqua Billing Co',
            'company_code' => 'INV-CO',
            'status' => 'active',
        ]);

        CompanySetting::create([
            'company_id' => $this->company->id,
            'company_name' => 'Marina Aqua Billing Co',
            'invoice_prefix' => 'MA-',
            'default_tax_rate' => 18.00,
        ]);

        $this->user = User::factory()->create([
            'company_id' => $this->company->id,
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->dealer = Dealer::create([
            'company_id' => $this->company->id,
            'name' => 'Test Buyer Dealer',
            'code' => 'DLR-01',
            'phone' => '9876543210',
            'status' => 'active',
        ]);

        $category = ProductCategory::create([
            'company_id' => $this->company->id,
            'name' => 'Water',
            'code' => 'WTR',
            'is_active' => true,
        ]);

        $unit = Unit::create([
            'company_id' => $this->company->id,
            'name' => 'Can',
            'code' => 'CAN',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'company_id' => $this->company->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'name' => '20L Mineral Water Can',
            'sku' => '20L-CAN',
            'default_price' => 50.00,
            'track_stock' => false,
            'is_active' => true,
        ]);
    }

    protected function baseInvoicePayload(array $overrides = []): array
    {
        return array_merge([
            'customer_type' => 'dealer',
            'dealer_id' => $this->dealer->id,
            'invoice_type' => 'with_gst',
            'invoice_date' => '2026-11-30',
            'status' => 'finalized',
            'is_final' => true,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'item_description' => '20L Mineral Water Can',
                    'quantity' => 10,
                    'unit' => 'Can',
                    'unit_price' => 50.00,
                    'tax_rate' => 18.0,
                    'cgst_rate' => 9.0,
                    'sgst_rate' => 9.0,
                ],
            ],
        ], $overrides);
    }

    public function test_create_invoices_with_all_copy_types_and_draft_edit(): void
    {
        Sanctum::actingAs($this->user);

        // 1. Create with Original for Buyer
        $resOriginal = $this->postJson('/api/v1/invoices', $this->baseInvoicePayload([
            'copy_type' => 'original',
        ]))->assertStatus(201);
        $resOriginal->assertJsonPath('data.copy_type', 'original');

        // 2. Create with Duplicate for Transporter
        $resDuplicate = $this->postJson('/api/v1/invoices', $this->baseInvoicePayload([
            'copy_type' => 'duplicate',
        ]))->assertStatus(201);
        $resDuplicate->assertJsonPath('data.copy_type', 'duplicate');

        // 3. Create with Triplicate for Supplier
        $resTriplicate = $this->postJson('/api/v1/invoices', $this->baseInvoicePayload([
            'copy_type' => 'triplicate',
        ]))->assertStatus(201);
        $resTriplicate->assertJsonPath('data.copy_type', 'triplicate');

        // 4. Save as Draft with Duplicate for Transporter
        $draftRes = $this->postJson('/api/v1/invoices', $this->baseInvoicePayload([
            'status' => 'draft',
            'is_final' => false,
            'copy_type' => 'duplicate',
        ]))->assertStatus(201);
        $draftId = $draftRes->json('data.id');
        $draftRes->assertJsonPath('data.copy_type', 'duplicate');

        // 5. Fetch Draft and verify previously selected copy_type
        $this->getJson("/api/v1/invoices/{$draftId}")
            ->assertStatus(200)
            ->assertJsonPath('data.copy_type', 'duplicate');

        // 6. Change Copy Type to Triplicate for Supplier and save again
        $this->putJson("/api/v1/invoices/{$draftId}", $this->baseInvoicePayload([
            'status' => 'draft',
            'is_final' => false,
            'copy_type' => 'triplicate',
        ]))->assertStatus(200)->assertJsonPath('data.copy_type', 'triplicate');

        $this->assertDatabaseHas('invoices', [
            'id' => $draftId,
            'copy_type' => 'triplicate',
        ]);
    }

    public function test_html_view_and_backend_pdf_for_copy_types_and_legacy_fallback(): void
    {
        Sanctum::actingAs($this->user);

        $res = $this->postJson('/api/v1/invoices', $this->baseInvoicePayload([
            'copy_type' => 'duplicate',
        ]))->assertStatus(201);
        $invoiceId = $res->json('data.id');

        // 7. Verify HTML preview displays correct copy type via /view and /html
        $this->get("/api/v1/invoices/{$invoiceId}/view")
            ->assertStatus(200)
            ->assertSee('DUPLICATE FOR TRANSPORTER');

        $this->get("/api/v1/invoices/{$invoiceId}/view?copy_type=original")
            ->assertStatus(200)
            ->assertSee('ORIGINAL FOR BUYER');

        $this->get("/api/v1/invoices/{$invoiceId}/html?copy_type=triplicate")
            ->assertStatus(200)
            ->assertSee('TRIPLICATE FOR SUPPLIER');

        // 8. Download PDF endpoint returns valid PDF
        $pdfRes = $this->get("/api/v1/invoices/{$invoiceId}/pdf?copy_type=duplicate");
        $pdfRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $pdfRes->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // 9. Print PDF endpoint returns valid inline PDF
        $printRes = $this->get("/api/v1/invoices/{$invoiceId}/print?copy_type=triplicate");
        $printRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $printRes->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $printRes->getContent());

        // 10. Legacy invoice without saved copy_type defaults to ORIGINAL FOR BUYER
        Invoice::withoutGlobalScopes()->where('id', $invoiceId)->update(['copy_type' => null]);
        $this->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertStatus(200)
            ->assertJsonPath('data.copy_type', 'original');

        $this->get("/api/v1/invoices/{$invoiceId}/view")
            ->assertStatus(200)
            ->assertSee('ORIGINAL FOR BUYER');
    }

    public function test_amount_in_words_and_html_layout_corrections(): void
    {
        $billing = app(\App\Services\BillingService::class);

        $this->assertEquals('Rupees One Thousand Only', $billing->numberToIndianWords(1000));
        $this->assertEquals('Rupees One Thousand Nine Hundred Ninety Seven Only', $billing->numberToIndianWords(1997));
        $this->assertEquals('Rupees Eleven Thousand Nine Hundred Ninety Seven Only', $billing->numberToIndianWords(11997));
        $this->assertEquals('Rupees Twenty Five Thousand Four Hundred Fifty Only', $billing->numberToIndianWords(25450));
        $this->assertEquals('Rupees Ninety Nine Thousand Nine Hundred Ninety Nine Only', $billing->numberToIndianWords(99999));
        $this->assertEquals('Rupees Eleven Thousand Nine Hundred Ninety Seven and Fifty Paise Only', $billing->numberToIndianWords(11997.50));

        Sanctum::actingAs($this->user);

        // 10167.00 + 18% GST = 11997.06 -> grand_total rounded = 11997.00
        $res = $this->postJson('/api/v1/invoices', [
            'customer_type' => 'dealer',
            'dealer_id' => $this->dealer->id,
            'customer_name' => $this->dealer->name,
            'invoice_type' => 'with_gst',
            'copy_type' => 'triplicate',
            'invoice_date' => '2026-12-01',
            'terms' => 'Goods once sold will not be taken back.',
            'status' => 'finalized',
            'is_final' => true,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'item_description' => '20L Mineral Water',
                    'quantity' => 1,
                    'unit' => 'Can',
                    'unit_price' => 10166.94,
                    'cgst_rate' => 9,
                    'sgst_rate' => 9,
                ],
            ],
        ])->assertStatus(201);

        $invoiceId = $res->json('data.id');
        $htmlRes = $this->get("/api/v1/invoices/{$invoiceId}/view?copy_type=triplicate")
            ->assertStatus(200);

        $content = $htmlRes->getContent();
        $this->assertStringContainsString('Rupees Eleven Thousand Nine Hundred Ninety Seven Only', $content);
        $this->assertStringNotContainsString('Thousands', $content);
        $this->assertStringContainsString('width: 7%;', $content);
        $this->assertStringContainsString('width: 8%;', $content);
        $this->assertStringContainsString('width: 9%;', $content);
        $this->assertStringContainsString('color: #003366; text-transform: uppercase; margin-bottom: 1pt;">Declaration / Disclaimer:', $content);
        $this->assertStringContainsString('color: #003366; padding: 2.5pt 0;">Grand Total', $content);
    }
}
