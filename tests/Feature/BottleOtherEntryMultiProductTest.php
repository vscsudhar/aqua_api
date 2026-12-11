<?php

namespace Tests\Feature;

use App\Models\BottleOtherEntry;
use App\Models\BottleOtherEntryItem;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BottleOtherEntryMultiProductTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;

    protected Company $companyB;

    protected User $userA;

    protected User $userB;

    protected Product $bottle20L;

    protected Product $bottle10L;

    protected Product $bottle5L;

    protected Product $bottle2L;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = Company::create(['name' => 'Marina Aqua A', 'company_code' => 'MAA', 'is_active' => true]);
        $this->companyB = Company::create(['name' => 'Marina Aqua B', 'company_code' => 'MAB', 'is_active' => true]);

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

        $this->actingAs($this->userA, 'sanctum');

        $category = ProductCategory::create(['company_id' => $this->companyA->id, 'name' => 'Bottles', 'code' => 'BOT']);
        $unit = Unit::create(['company_id' => $this->companyA->id, 'name' => 'Bottle', 'code' => 'BTL']);

        $this->bottle20L = Product::create([
            'company_id' => $this->companyA->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'name' => '20 Litre Bottle',
            'sku' => '20L',
            'product_type' => 'bottle',
            'default_price' => 50,
            'is_active' => true,
        ]);
        $this->bottle10L = Product::create([
            'company_id' => $this->companyA->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'name' => '10 Litre Bottle',
            'sku' => '10L',
            'product_type' => 'bottle',
            'default_price' => 30,
            'is_active' => true,
        ]);
        $this->bottle5L = Product::create([
            'company_id' => $this->companyA->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'name' => '5 Litre Bottle',
            'sku' => '5L',
            'product_type' => 'bottle',
            'default_price' => 20,
            'is_active' => true,
        ]);
        $this->bottle2L = Product::create([
            'company_id' => $this->companyA->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'name' => '2 Litre Bottle',
            'sku' => '2L',
            'product_type' => 'bottle',
            'default_price' => 15,
            'is_active' => true,
        ]);
    }

    public function test_can_create_single_product_and_multi_product_entries(): void
    {
        // 1. Single-product entry via items array
        $singleResp = $this->actingAs($this->userA, 'sanctum')
            ->postJson('/api/v1/bottle-ledger/others', [
                'entry_date' => '2026-12-05',
                'notes' => 'Single item',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 4, 'amount' => 50],
                ],
            ]);

        $singleResp->assertStatus(201)
            ->assertJsonPath('data.quantity', 4)
            ->assertJsonPath('data.total_amount', 200)
            ->assertJsonCount(1, 'data.items');

        // 2. Multi-product entry with different quantities
        $multiResp = $this->actingAs($this->userA, 'sanctum')
            ->postJson('/api/v1/bottle-ledger/others', [
                'entry_date' => '2026-12-06',
                'notes' => 'Multi-product retail',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 10, 'amount' => 50],
                    ['product_id' => $this->bottle10L->id, 'quantity' => 5, 'amount' => 30],
                    ['product_id' => $this->bottle5L->id, 'quantity' => 8, 'amount' => 20],
                    ['product_id' => $this->bottle2L->id, 'quantity' => 12, 'amount' => 15],
                ],
            ]);

        $multiResp->assertStatus(201)
            ->assertJsonPath('data.quantity', 35)
            ->assertJsonPath('data.total_amount', 990)
            ->assertJsonCount(4, 'data.items');

        $entryId = $multiResp->json('data.id');
        $this->assertDatabaseCount('bottle_other_entries', 2);
        $this->assertDatabaseCount('bottle_other_entry_items', 5);

        // Verify GET /others/{id} returns complete details
        $showResp = $this->actingAs($this->userA, 'sanctum')
            ->getJson("/api/v1/bottle-ledger/others/{$entryId}");
        $showResp->assertStatus(200)
            ->assertJsonPath('data.id', $entryId)
            ->assertJsonCount(4, 'data.items');
    }

    public function test_prevents_duplicate_products_and_invalid_payloads(): void
    {
        $dupResp = $this->actingAs($this->userA, 'sanctum')
            ->postJson('/api/v1/bottle-ledger/others', [
                'entry_date' => '2026-12-06',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 5, 'amount' => 50],
                    ['product_id' => $this->bottle20L->id, 'quantity' => 3, 'amount' => 50],
                ],
            ]);
        $dupResp->assertStatus(422);

        $zeroQtyResp = $this->actingAs($this->userA, 'sanctum')
            ->postJson('/api/v1/bottle-ledger/others', [
                'entry_date' => '2026-12-06',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 0, 'amount' => 50],
                ],
            ]);
        $zeroQtyResp->assertStatus(422);

        $emptyItemsResp = $this->actingAs($this->userA, 'sanctum')
            ->postJson('/api/v1/bottle-ledger/others', [
                'entry_date' => '2026-12-06',
                'items' => [],
            ]);
        $emptyItemsResp->assertStatus(422);
    }

    public function test_edit_updates_quantities_adds_and_removes_products_without_duplicating_entry(): void
    {
        $createResp = $this->actingAs($this->userA, 'sanctum')
            ->postJson('/api/v1/bottle-ledger/others', [
                'entry_date' => '2026-12-07',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 10, 'amount' => 50],
                    ['product_id' => $this->bottle10L->id, 'quantity' => 5, 'amount' => 30],
                ],
            ]);
        $createResp->assertStatus(201);
        $entryId = $createResp->json('data.id');

        // Edit: update 20L qty to 12, remove 10L, add 5L qty 6
        $updateResp = $this->actingAs($this->userA, 'sanctum')
            ->putJson("/api/v1/bottle-ledger/others/{$entryId}", [
                'entry_date' => '2026-12-07',
                'notes' => 'Updated items',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 12, 'amount' => 50],
                    ['product_id' => $this->bottle5L->id, 'quantity' => 6, 'amount' => 20],
                ],
            ]);

        $updateResp->assertStatus(200)
            ->assertJsonPath('data.id', $entryId)
            ->assertJsonPath('data.quantity', 18)
            ->assertJsonPath('data.total_amount', 720)
            ->assertJsonCount(2, 'data.items');

        $this->assertDatabaseCount('bottle_other_entries', 1);
        $this->assertSoftDeleted('bottle_other_entry_items', [
            'bottle_other_entry_id' => $entryId,
            'product_id' => $this->bottle10L->id,
        ]);
        $this->assertDatabaseHas('bottle_other_entry_items', [
            'bottle_other_entry_id' => $entryId,
            'product_id' => $this->bottle20L->id,
            'quantity' => 12,
        ]);
        $this->assertDatabaseHas('bottle_other_entry_items', [
            'bottle_other_entry_id' => $entryId,
            'product_id' => $this->bottle5L->id,
            'quantity' => 6,
        ]);
    }

    public function test_delete_soft_deletes_entry_and_items_leaving_other_entries_intact(): void
    {
        $first = $this->actingAs($this->userA, 'sanctum')
            ->postJson('/api/v1/bottle-ledger/others', [
                'entry_date' => '2026-12-08',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 5, 'amount' => 50],
                    ['product_id' => $this->bottle10L->id, 'quantity' => 3, 'amount' => 30],
                ],
            ]);
        $second = $this->actingAs($this->userA, 'sanctum')
            ->postJson('/api/v1/bottle-ledger/others', [
                'entry_date' => '2026-12-08',
                'items' => [
                    ['product_id' => $this->bottle5L->id, 'quantity' => 4, 'amount' => 20],
                ],
            ]);

        $firstId = $first->json('data.id');
        $secondId = $second->json('data.id');

        $delResp = $this->actingAs($this->userA, 'sanctum')
            ->deleteJson("/api/v1/bottle-ledger/others/{$firstId}");
        $delResp->assertStatus(200);

        $this->assertSoftDeleted('bottle_other_entries', ['id' => $firstId]);
        $this->assertEquals(0, BottleOtherEntryItem::where('bottle_other_entry_id', $firstId)->count());

        $this->assertDatabaseHas('bottle_other_entries', ['id' => $secondId, 'deleted_at' => null]);
        $this->assertEquals(1, BottleOtherEntryItem::where('bottle_other_entry_id', $secondId)->count());
    }

    public function test_legacy_single_product_entry_remains_accessible_and_editable(): void
    {
        $legacy = BottleOtherEntry::create([
            'company_id' => $this->companyA->id,
            'entry_date' => '2026-12-02',
            'product_id' => $this->bottle20L->id,
            'quantity' => 7,
            'amount' => 50,
            'total_amount' => 350,
            'notes' => 'Legacy row',
            'created_by' => $this->userA->id,
        ]);

        $showResp = $this->actingAs($this->userA, 'sanctum')
            ->getJson("/api/v1/bottle-ledger/others/{$legacy->id}");
        $showResp->assertStatus(200)
            ->assertJsonPath('data.quantity', 7)
            ->assertJsonPath('data.total_amount', 350)
            ->assertJsonCount(1, 'data.items');

        $stmtResp = $this->actingAs($this->userA, 'sanctum')
            ->getJson('/api/v1/bottle-ledger/others?year=2026&month=12');
        $stmtResp->assertStatus(200)
            ->assertJsonPath('data.total_bottle_count', 7)
            ->assertJsonPath('data.grand_total_amount', 350);

        // Upgrade legacy entry to multi-product on edit
        $editResp = $this->actingAs($this->userA, 'sanctum')
            ->putJson("/api/v1/bottle-ledger/others/{$legacy->id}", [
                'entry_date' => '2026-12-02',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 7, 'amount' => 50],
                    ['product_id' => $this->bottle10L->id, 'quantity' => 2, 'amount' => 30],
                ],
            ]);
        $editResp->assertStatus(200)
            ->assertJsonPath('data.quantity', 9)
            ->assertJsonPath('data.total_amount', 410)
            ->assertJsonCount(2, 'data.items');
    }

    public function test_unauthorized_and_cross_company_access_is_blocked(): void
    {
        $entryResp = $this->actingAs($this->userA, 'sanctum')
            ->postJson('/api/v1/bottle-ledger/others', [
                'entry_date' => '2026-12-09',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 5, 'amount' => 50],
                ],
            ]);
        $entryId = $entryResp->json('data.id');

        $this->actingAs($this->userB, 'sanctum')
            ->getJson("/api/v1/bottle-ledger/others/{$entryId}")
            ->assertStatus(404);

        $this->actingAs($this->userB, 'sanctum')
            ->putJson("/api/v1/bottle-ledger/others/{$entryId}", [
                'entry_date' => '2026-12-09',
                'items' => [
                    ['product_id' => $this->bottle20L->id, 'quantity' => 1, 'amount' => 50],
                ],
            ])
            ->assertStatus(404);

        $this->actingAs($this->userB, 'sanctum')
            ->deleteJson("/api/v1/bottle-ledger/others/{$entryId}")
            ->assertStatus(404);
    }
}
