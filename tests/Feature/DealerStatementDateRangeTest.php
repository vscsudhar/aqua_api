<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\DealerLedgerEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DealerStatementDateRangeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Dealer $dealer;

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

        // Prior entry (before 2026-12-01): +500 debit, -200 credit => +300 net => opening before Dec 1 = 1300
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
        DealerLedgerEntry::create([
            'dealer_id' => $this->dealer->id,
            'entry_date' => '2026-11-29',
            'entry_type' => 'payment',
            'reference_no' => 'PAY-100',
            'debit' => 0.00,
            'credit' => 200.00,
            'balance' => 1300.00,
            'narration' => 'Nov payment',
        ]);

        // In-range entries (2026-12-01 to 2026-12-03)
        DealerLedgerEntry::create([
            'dealer_id' => $this->dealer->id,
            'entry_date' => '2026-12-01',
            'entry_type' => 'supply',
            'reference_no' => 'SUP-101',
            'debit' => 800.00,
            'credit' => 0.00,
            'balance' => 2100.00,
            'narration' => 'Dec 1 supply',
        ]);
        DealerLedgerEntry::create([
            'dealer_id' => $this->dealer->id,
            'entry_date' => '2026-12-03',
            'entry_type' => 'payment',
            'reference_no' => 'PAY-101',
            'debit' => 0.00,
            'credit' => 350.00,
            'balance' => 1750.00,
            'narration' => 'Dec 3 payment',
        ]);

        // Out-of-range entry (after 2026-12-03)
        DealerLedgerEntry::create([
            'dealer_id' => $this->dealer->id,
            'entry_date' => '2026-12-04',
            'entry_type' => 'supply',
            'reference_no' => 'SUP-102',
            'debit' => 600.00,
            'credit' => 0.00,
            'balance' => 2350.00,
            'narration' => 'Dec 4 supply',
        ]);
    }

    public function test_date_range_filter_computes_accurate_opening_closing_and_transactions(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/dealers/{$this->dealer->id}/statement?start_date=2026-12-01&end_date=2026-12-03");

        $response->assertStatus(200)
            ->assertJsonPath('data.period.start_date', '2026-12-01')
            ->assertJsonPath('data.period.end_date', '2026-12-03')
            ->assertJsonPath('data.summary.opening_balance', 1300)
            ->assertJsonPath('data.summary.total_debit', 800)
            ->assertJsonPath('data.summary.total_credit', 350)
            ->assertJsonPath('data.summary.closing_balance', 1750);

        $transactions = $response->json('data.transactions');
        $this->assertCount(2, $transactions);
        $this->assertSame('2026-12-01', $transactions[0]['entry_date']);
        $this->assertSame(2100, $transactions[0]['balance']);
        $this->assertSame('2026-12-03', $transactions[1]['entry_date']);
        $this->assertSame(1750, $transactions[1]['balance']);
    }

    public function test_default_statement_period_uses_first_of_current_month_to_today(): void
    {
        $now = Carbon::now('Asia/Kolkata');
        $expectedStart = $now->copy()->startOfMonth()->toDateString();
        $expectedEnd = $now->toDateString();

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/dealers/{$this->dealer->id}/statement");

        $response->assertStatus(200)
            ->assertJsonPath('data.period.start_date', $expectedStart)
            ->assertJsonPath('data.period.end_date', $expectedEnd);
    }

    public function test_invalid_date_range_returns_422(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/dealers/{$this->dealer->id}/statement?start_date=2026-12-05&end_date=2026-12-01");

        $response->assertStatus(422);
    }

    public function test_empty_date_range_returns_zero_transactions_and_matching_opening_closing_balance(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/dealers/{$this->dealer->id}/statement?start_date=2026-10-01&end_date=2026-10-15");

        $response->assertStatus(200)
            ->assertJsonPath('data.summary.opening_balance', 1000)
            ->assertJsonPath('data.summary.total_debit', 0)
            ->assertJsonPath('data.summary.total_credit', 0)
            ->assertJsonPath('data.summary.closing_balance', 1000)
            ->assertJsonCount(0, 'data.transactions');
    }

    public function test_month_wise_query_continues_to_work(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/dealers/{$this->dealer->id}/statement?month=12&year=2026");

        $response->assertStatus(200)
            ->assertJsonPath('data.period.start_date', '2026-12-01')
            ->assertJsonPath('data.period.end_date', '2026-12-31')
            ->assertJsonPath('data.summary.opening_balance', 1300)
            ->assertJsonPath('data.summary.total_debit', 1400)
            ->assertJsonPath('data.summary.total_credit', 350)
            ->assertJsonPath('data.summary.closing_balance', 2350)
            ->assertJsonCount(3, 'data.transactions');
    }

    public function test_statement_pdf_endpoint_returns_a4_pdf_for_selected_date_range(): void
    {
        $monthlyResponse = $this->actingAs($this->user, 'sanctum')
            ->get("/api/v1/dealers/{$this->dealer->id}/statement/pdf?start_date=2026-12-01&end_date=2026-12-03&view_type=monthly");

        $monthlyResponse->assertStatus(200);
        $this->assertStringContainsString(
            'application/pdf',
            (string) $monthlyResponse->headers->get('content-type')
        );
        $this->assertStringContainsString(
            'Dealer_Monthly_Statement_',
            (string) $monthlyResponse->headers->get('content-disposition')
        );

        $detailsResponse = $this->actingAs($this->user, 'sanctum')
            ->get("/api/v1/dealers/{$this->dealer->id}/statement/pdf?start_date=2026-12-01&end_date=2026-12-03&view_type=details");

        $detailsResponse->assertStatus(200);
        $this->assertStringContainsString(
            'application/pdf',
            (string) $detailsResponse->headers->get('content-type')
        );
        $this->assertStringContainsString(
            'Dealer_Transaction_Details_',
            (string) $detailsResponse->headers->get('content-disposition')
        );
    }
}
