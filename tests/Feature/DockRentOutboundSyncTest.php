<?php

namespace Tests\Feature;

use App\Jobs\DeliverDockRentSyncEventJob;
use App\Models\Company;
use App\Models\Plan;
use App\Models\SyncOutboxEvent;
use App\Models\User;
use App\Services\CentralAuth\DockRentSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DockRentOutboundSyncTest extends TestCase
{
    use RefreshDatabase;

    private Plan $plan;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->plan = Plan::create([
            'name' => 'Pro',
            'price' => 1499.00,
            'duration' => '30 Days',
            'max_users' => 10,
            'status' => 'active',
        ]);

        $this->superAdmin = User::create([
            'company_id' => null,
            'name' => 'Super Admin',
            'email' => 'sa-sync@test.com',
            'username' => 'sa_sync',
            'password' => Hash::make('secret123'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        config([
            'central_auth.dockrent_base_url' => 'https://dockrent-api.example.test',
            'central_auth.internal_key_id' => 'current',
            'central_auth.internal_secrets.current' => 'shared-sync-secret',
            'central_auth.sync_max_attempts' => 3,
        ]);
    }

    public function test_company_create_and_user_create_produce_atomic_outbox_events_without_passwords(): void
    {
        Queue::fake();

        $res = $this->actingAs($this->superAdmin)->postJson('/api/v1/super-admin/companies', [
            'name' => 'Synced Water Co',
            'admin_email' => 'admin-sync1@test.com',
            'admin_password' => 'TopSecretPass!',
            'plan_id' => $this->plan->id,
            'status' => 'active',
            'app_access' => 'both',
        ])->assertStatus(201);

        $companyId = $res->json('data.company.id');

        $companyEvent = SyncOutboxEvent::query()
            ->where('event_type', 'company.sync')
            ->where('aggregate_id', $companyId)
            ->first();
        $userEvent = SyncOutboxEvent::query()
            ->where('event_type', 'user.sync')
            ->first();

        $this->assertNotNull($companyEvent);
        $this->assertNotNull($userEvent);
        $this->assertSame('both', $companyEvent->payload['app_access']);
        $this->assertArrayNotHasKey('password', $userEvent->payload);
        $this->assertArrayNotHasKey('password_hash', $userEvent->payload);

        Queue::assertPushed(DeliverDockRentSyncEventJob::class, 2);

        // Staff user creation also records user.sync without password
        $this->actingAs($this->superAdmin)->postJson("/api/v1/super-admin/companies/{$companyId}/users", [
            'name' => 'Staff Sync',
            'email' => 'staff-sync1@test.com',
            'password' => 'StaffSecret123!',
            'role' => 'manager',
        ])->assertStatus(201);

        $staffEvent = SyncOutboxEvent::query()
            ->where('event_type', 'user.sync')
            ->orderByDesc('id')
            ->first();
        $this->assertSame('staff-sync1@test.com', $staffEvent->payload['email']);
        $this->assertArrayNotHasKey('password', $staffEvent->payload);
    }

    public function test_hmac_canonicalization_and_async_delivery_retry_reuse_same_event_id(): void
    {
        $company = Company::create([
            'company_code' => 'CMP-9601',
            'company_type' => 'main',
            'name' => 'HMAC Outbox Co',
            'plan_id' => $this->plan->id,
            'expires_at' => now()->addDays(30)->toDateString(),
            'status' => 'active',
            'app_access' => 'dockrent',
        ]);

        /** @var DockRentSyncService $service */
        $service = app(DockRentSyncService::class);
        $event = $service->recordCompanySync($company);

        // 1. Retryable 503 failure increments attempt_count and schedules retry
        Http::fake([
            'https://dockrent-api.example.test/api/v1/internal/sync/company' => Http::sequence()
                ->push(['status' => 'error', 'message' => 'Temporarily down'], 503)
                ->push(['status' => 'success', 'data' => ['acknowledged' => true]], 200),
        ]);

        $r1 = $service->deliverAsync($event->id);
        $this->assertFalse($r1['ok']);
        $this->assertTrue($r1['should_retry']);

        $event->refresh();
        $this->assertSame(SyncOutboxEvent::STATUS_PENDING, $event->status);
        $this->assertSame(1, $event->attempt_count);
        $this->assertNotNull($event->next_retry_at);

        // 2. Retry succeeds with exact same event_id and valid HMAC canonical signature
        $r2 = $service->deliverAsync($event->id);
        $this->assertTrue($r2['ok']);

        $event->refresh();
        $this->assertSame(SyncOutboxEvent::STATUS_DELIVERED, $event->status);
        $this->assertSame(2, $event->attempt_count);
        $this->assertNotNull($event->delivered_at);

        Http::assertSent(function (HttpRequest $request) use ($event): bool {
            $ts = $request->header('X-Sync-Timestamp')[0] ?? '';
            $nonce = $request->header('X-Sync-Nonce')[0] ?? '';
            $sig = $request->header('X-Sync-Signature')[0] ?? '';
            $canonical = "POST\n/api/v1/internal/sync/company\n{$ts}\n{$nonce}\n".$request->body();
            $expected = hash_hmac('sha256', $canonical, 'shared-sync-secret');

            return hash_equals($expected, $sig)
                && ($request->data()['event_id'] ?? null) === $event->event_id;
        });
    }

    public function test_permanent_conflict_marks_failed_without_infinite_retry(): void
    {
        $company = Company::create([
            'company_code' => 'CMP-9602',
            'company_type' => 'main',
            'name' => 'Conflict Co',
            'plan_id' => $this->plan->id,
            'expires_at' => now()->addDays(30)->toDateString(),
            'status' => 'active',
            'app_access' => 'both',
        ]);
        $user = User::create([
            'company_id' => $company->id,
            'name' => 'Conflict User',
            'email' => 'conflict-u@test.com',
            'username' => 'conflictu',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        /** @var DockRentSyncService $service */
        $service = app(DockRentSyncService::class);
        $event = $service->recordUserSync($user);

        Http::fake([
            'https://dockrent-api.example.test/api/v1/internal/sync/user' => Http::response([
                'status' => 'error',
                'message' => 'Email conflict with an existing DockRent user; auto-merge is prohibited.',
            ], 409),
        ]);

        $res = $service->deliverAsync($event->id);
        $this->assertFalse($res['ok']);
        $this->assertFalse($res['should_retry']);

        $event->refresh();
        $this->assertSame(SyncOutboxEvent::STATUS_FAILED, $event->status);
        $this->assertSame(409, $event->last_http_status);
    }

    public function test_strict_blocking_revocation_waits_for_ack_and_fails_on_dockrent_outage(): void
    {
        $company = Company::create([
            'company_code' => 'CMP-9603',
            'company_type' => 'main',
            'name' => 'Strict Revoke Co',
            'plan_id' => $this->plan->id,
            'expires_at' => now()->addDays(30)->toDateString(),
            'status' => 'active',
            'app_access' => 'both',
        ]);

        // 1. Outage during both -> aqua returns error (503) and keeps durable pending outbox event
        Queue::fake();
        Http::fake([
            'https://dockrent-api.example.test/api/v1/internal/sync/revoke' => Http::sequence()
                ->push(['status' => 'error', 'message' => 'DockRent unavailable'], 503)
                ->push(['status' => 'success', 'data' => ['acknowledged' => true]], 200),
        ]);

        $this->actingAs($this->superAdmin)->putJson("/api/v1/super-admin/companies/{$company->id}", [
            'name' => 'Strict Revoke Co',
            'plan_id' => $this->plan->id,
            'status' => 'active',
            'app_access' => 'aqua',
        ])->assertStatus(503);

        $outbox = SyncOutboxEvent::query()
            ->where('event_type', 'access.revoke')
            ->where('aggregate_id', $company->id)
            ->firstOrFail();

        $this->assertSame(SyncOutboxEvent::STATUS_PENDING, $outbox->status);
        $this->assertTrue($outbox->is_strict_blocking);

        // 2. Manual SuperAdmin retry succeeds once DockRent is back
        $this->actingAs($this->superAdmin)
            ->postJson("/api/v1/super-admin/sync-outbox/{$outbox->id}/retry")
            ->assertOk();

        $this->assertSame(SyncOutboxEvent::STATUS_DELIVERED, $outbox->fresh()->status);

        // 3. SuperAdmin diagnostics endpoint lists outbox events without exposing secrets
        $this->actingAs($this->superAdmin)
            ->getJson('/api/v1/super-admin/sync-outbox')
            ->assertOk()
            ->assertJsonMissing(['shared-sync-secret']);
    }

    public function test_user_deactivation_and_removal_trigger_strict_blocking_revocation(): void
    {
        $company = Company::create([
            'company_code' => 'CMP-9604',
            'company_type' => 'main',
            'name' => 'User Revoke Co',
            'plan_id' => $this->plan->id,
            'expires_at' => now()->addDays(30)->toDateString(),
            'status' => 'active',
            'app_access' => 'dockrent',
        ]);
        $staff = User::create([
            'company_id' => $company->id,
            'name' => 'Staff Member',
            'email' => 'staff-rev@test.com',
            'username' => 'staffrev',
            'password' => Hash::make('secret123'),
            'role' => 'sales_rep',
            'is_active' => true,
        ]);

        Http::fake([
            'https://dockrent-api.example.test/api/v1/internal/sync/revoke' => Http::response([
                'status' => 'success',
                'data' => ['acknowledged' => true],
            ], 200),
        ]);

        // Deactivate user -> strict revocation acknowledged
        $this->actingAs($this->superAdmin)
            ->patchJson("/api/v1/super-admin/companies/{$company->id}/users/{$staff->id}/toggle-status")
            ->assertOk();

        $this->assertDatabaseHas('sync_outbox_events', [
            'event_type' => 'access.revoke',
            'aggregate_id' => $staff->id,
            'status' => SyncOutboxEvent::STATUS_DELIVERED,
        ]);

        // Delete user -> membership_removed strict revocation acknowledged
        $this->actingAs($this->superAdmin)
            ->deleteJson("/api/v1/super-admin/companies/{$company->id}/users/{$staff->id}")
            ->assertOk();

        $this->assertSame(2, SyncOutboxEvent::query()->where('event_type', 'access.revoke')->count());
    }
}
