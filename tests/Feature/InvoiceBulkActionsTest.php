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

class InvoiceBulkActionsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;
    protected Company $companyB;
    protected User $userA;
    protected User $userB;
    protected Dealer $dealerA;
    protected Product $productA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = Company::create([
            'name' => 'Marina Aqua Bulk Co',
            'company_code' => 'BULK-A',
            'status' => 'active',
        ]);

        $this->companyB = Company::create([
            'name' => 'Other Aqua Co',
            'company_code' => 'BULK-B',
            'status' => 'active',
        ]);

        CompanySetting::create([
            'company_id' => $this->companyA->id,
            'company_name' => 'Marina Aqua Bulk Co',
            'invoice_prefix' => 'MA-',
            'default_tax_rate' => 18.00,
        ]);

        CompanySetting::create([
            'company_id' => $this->companyB->id,
            'company_name' => 'Other Aqua Co',
            'invoice_prefix' => 'OB-',
            'default_tax_rate' => 18.00,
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
            'name' => 'Bulk Dealer A',
            'code' => 'DLR-BA',
            'phone' => '9876543210',
            'status' => 'active',
        ]);

        $cat = ProductCategory::create([
            'company_id' => $this->companyA->id,
            'name' => 'Water',
            'code' => 'WTR',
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
            'name' => '20L Mineral Water',
            'sku' => '20L-MW',
            'default_price' => 100.00,
            'tax_rate' => 18.00,
            'is_active' => true,
        ]);
    }

    protected function createInvoice(int $itemCount = 1, string $descPrefix = 'Item'): array
    {
        $items = [];
        for ($i = 1; $i <= $itemCount; $i++) {
            $items[] = [
                'product_id' => $this->productA->id,
                'item_description' => "{$descPrefix} #{$i}",
                'quantity' => 1,
                'unit' => 'Can',
                'unit_price' => 100.00,
                'cgst_rate' => 9,
                'sgst_rate' => 9,
            ];
        }

        return $this->postJson('/api/v1/invoices', [
            'customer_type' => 'dealer',
            'dealer_id' => $this->dealerA->id,
            'customer_name' => $this->dealerA->name,
            'invoice_type' => 'with_gst',
            'copy_type' => 'original',
            'invoice_date' => '2026-12-01',
            'items' => $items,
        ])->assertStatus(201)->json('data');
    }

    public function test_bulk_download_and_print_with_multipage_page_breaks_and_copy_types(): void
    {
        Sanctum::actingAs($this->userA);

        // Invoice 1: 10 items -> 2 pages (>8 items)
        $inv1 = $this->createInvoice(10, 'Inv1Item');
        // Invoice 2: 1 item -> 1 page (must start on Page 3!)
        $inv2 = $this->createInvoice(1, 'Inv2Item');
        // Invoice 3: 1 item -> 1 page (must start on Page 4!)
        $inv3 = $this->createInvoice(1, 'Inv3Item');

        $ids = [$inv1['id'], $inv2['id'], $inv3['id']];

        // Single-item bulk download also works
        $singleBulk = $this->postJson('/api/v1/invoices/bulk-download', [
            'invoice_ids' => [$inv1['id']],
            'copy_type' => 'original',
        ])->assertStatus(200)->assertJsonPath('data.invoice_count', 1);
        $this->assertNotEmpty($singleBulk->json('data.download_url'));

        // Multi-invoice bulk download & bulk print across Original, Duplicate, Triplicate
        foreach ([
            'original' => 'ORIGINAL FOR BUYER',
            'duplicate' => 'DUPLICATE FOR TRANSPORTER',
            'triplicate' => 'TRIPLICATE FOR SUPPLIER',
        ] as $slug => $expectedLabel) {
            $dlRes = $this->postJson('/api/v1/invoices/bulk-download', [
                'invoice_ids' => $ids,
                'copy_type' => $slug,
            ])->assertStatus(200)
              ->assertJsonPath('success', true)
              ->assertJsonPath('data.file_type', 'application/pdf')
              ->assertJsonPath('data.filename', 'Marina_Aqua_Invoices_Bulk.pdf')
              ->assertJsonPath('data.invoice_count', 3)
              ->assertJsonPath('data.copy_type', $slug);

            $printApiRes = $this->postJson('/api/v1/invoices/bulk-print', [
                'invoice_ids' => $ids,
                'copy_type' => $slug,
            ])->assertStatus(200)
              ->assertJsonPath('success', true)
              ->assertJsonPath('data.invoice_count', 3)
              ->assertJsonPath('data.copy_type', $slug);

            $downloadUrl = $dlRes->json('data.download_url');
            $printUrl = $printApiRes->json('data.print_url');

            auth()->forgetGuards();

            // Verify PDF download from storage
            $pdfRes = $this->get($downloadUrl)->assertStatus(200);
            $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('content-type'));
            $pdfBytes = $pdfRes->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
                ? file_get_contents($pdfRes->baseResponse->getFile()->getPathname())
                : $pdfRes->getContent();
            $this->assertStringStartsWith('%PDF-', (string) $pdfBytes);
            // Total pages = 2 (inv1) + 1 (inv2) + 1 (inv3) = 4 pages in the combined PDF!
            $this->assertSame(4, preg_match_all('/\/Type\s*\/Page\b/', (string) $pdfBytes));

            // Verify A4 bulk print HTML
            $htmlRes = $this->get($printUrl)->assertStatus(200);
            $html = $htmlRes->getContent();
            $this->assertStringContainsString($expectedLabel, $html);
            $this->assertStringContainsString($inv1['invoice_no'], $html);
            $this->assertStringContainsString($inv2['invoice_no'], $html);
            $this->assertStringContainsString($inv3['invoice_no'], $html);
            $this->assertStringContainsString('size: A4 portrait', $html);
            $this->assertStringContainsString('window.print()', $html);
            // Exactly 3 page-breaks for 4 total pages (no trailing blank page)
            $this->assertSame(3, substr_count($html, 'page-break-after: always; break-after: page;'));

            Sanctum::actingAs($this->userA);
        }
    }

    public function test_bulk_security_isolation_and_bulk_delete(): void
    {
        Sanctum::actingAs($this->userA);
        $invA1 = $this->createInvoice(1, 'A1');
        $invA2 = $this->createInvoice(1, 'A2');

        // Create invoice in Company B
        Sanctum::actingAs($this->userB);
        $dealerB = Dealer::create([
            'company_id' => $this->companyB->id,
            'name' => 'Dealer B',
            'code' => 'DLR-BB',
            'phone' => '9999999999',
            'status' => 'active',
        ]);
        $invB = $this->postJson('/api/v1/invoices', [
            'customer_type' => 'dealer',
            'dealer_id' => $dealerB->id,
            'customer_name' => $dealerB->name,
            'invoice_type' => 'with_gst',
            'invoice_date' => '2026-12-01',
            'items' => [
                ['item_description' => 'B Item', 'quantity' => 1, 'unit_price' => 100.00, 'cgst_rate' => 9, 'sgst_rate' => 9],
            ],
        ])->assertStatus(201)->json('data');

        // Unsigned bulk URLs must be rejected (403)
        auth()->forgetGuards();
        $this->get('/api/v1/invoices/signed-bulk/download?file=bulk_original_1234.pdf')->assertStatus(403);
        $this->get('/api/v1/invoices/signed-bulk/print?ids=1&company_id=1')->assertStatus(403);

        // User A cannot bulk download or bulk print mixed/unauthorized Company B invoice
        Sanctum::actingAs($this->userA);
        $this->postJson('/api/v1/invoices/bulk-download', [
            'invoice_ids' => [$invA1['id'], $invB['id']],
        ])->assertStatus(404);

        $this->postJson('/api/v1/invoices/bulk-print', [
            'invoice_ids' => [$invB['id']],
        ])->assertStatus(404);

        // Bulk delete with mixed IDs deletes ONLY authorized Company A invoices & reports Company B as failed
        $delRes = $this->postJson('/api/v1/invoices/bulk-delete', [
            'invoice_ids' => [$invA1['id'], $invA2['id'], $invB['id']],
        ])->assertStatus(200)
          ->assertJsonPath('data.deleted_count', 2);

        $this->assertEquals([$invA1['id'], $invA2['id']], $delRes->json('data.deleted_ids'));
        $this->assertCount(1, $delRes->json('data.failed'));
        $this->assertEquals($invB['id'], $delRes->json('data.failed.0.id'));

        // Company B's invoice still exists
        $this->assertDatabaseHas('invoices', ['id' => $invB['id']]);
        $this->assertDatabaseMissing('invoices', ['id' => $invA1['id']]);
        $this->assertDatabaseMissing('invoices', ['id' => $invA2['id']]);
    }
}
