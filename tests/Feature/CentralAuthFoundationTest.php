<?php

namespace Tests\Feature;

use App\Models\CentralAuthChallenge;
use App\Models\Company;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CentralAuthFoundationTest extends TestCase
{
    use RefreshDatabase;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plan = Plan::create([
            'name' => 'Standard',
            'price' => 999.00,
            'duration' => '30 Days',
            'max_users' => 10,
            'status' => 'active',
        ]);
        config(['central_auth.internal_secrets.current' => 'test-internal-secret']);
    }

    private function makeCompany(string $code, array $overrides = []): Company
    {
        return Company::create(array_merge([
            'company_code' => $code,
            'company_type' => 'main',
            'name' => "Company {$code}",
            'plan_id' => $this->plan->id,
            'expires_at' => now()->addDays(30)->toDateString(),
            'status' => 'active',
        ], $overrides));
    }

    private function makeUser(Company $company, string $email, array $overrides = []): User
    {
        return User::create(array_merge([
            'company_id' => $company->id,
            'name' => 'Test User',
            'email' => $email,
            'username' => explode('@', $email)[0],
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'is_active' => true,
        ], $overrides));
    }

    private function signedHeaders(
        array $payload,
        string $nonce = 'nonce-1',
        string $path = '/api/v1/internal/auth/verify-credentials',
        string $method = 'POST',
    ): array {
        $ts = (string) time();
        $raw = json_encode($payload);
        $canonical = implode("\n", [
            strtoupper($method),
            '/'.ltrim($path, '/'),
            $ts,
            $nonce,
            $raw,
        ]);
        $sig = hash_hmac('sha256', $canonical, 'test-internal-secret');

        return [
            'X-Sync-Key-Id' => 'current',
            'X-Sync-Timestamp' => $ts,
            'X-Sync-Nonce' => $nonce,
            'X-Sync-Signature' => $sig,
            'Content-Type' => 'application/json',
        ];
    }

    public function test_existing_aqua_user_default_app_access_login_compatibility(): void
    {
        $company = $this->makeCompany('CMP-9001'); // defaults to 'aqua'
        $user = $this->makeUser($company, 'aqua@test.com');

        $this->assertSame('aqua', $company->fresh()->resolvedAppAccess());

        $res = $this->postJson('/api/v1/auth/login', [
            'login' => 'aqua@test.com',
            'password' => 'secret123',
        ])->assertOk();

        $token = $res->json('data.token');
        $this->assertNotEmpty($token);
        $this->assertSame('aqua', $res->json('data.user.app_access'));

        // Unrelated Sanctum-protected endpoint works
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'aqua@test.com');
    }

    public function test_aqua_only_company_denied_dockrent_access(): void
    {
        $company = $this->makeCompany('CMP-0002', ['app_access' => 'aqua']);
        $this->makeUser($company, 'aquaonly@test.com');

        $this->postJson('/api/v1/auth/unified-login', [
            'login' => 'aquaonly@test.com',
            'password' => 'secret123',
            'app_context' => 'dockrent',
        ])->assertStatus(403);

        $payload = ['login' => 'aquaonly@test.com', 'password' => 'secret123'];
        $this->call(
            'POST',
            '/api/v1/internal/auth/verify-credentials',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($this->signedHeaders($payload, 'n-aqua')),
            json_encode($payload),
        )->assertStatus(403);
    }

    public function test_dockrent_only_user_denied_aqua_token_and_can_verify_for_dockrent(): void
    {
        $company = $this->makeCompany('CMP-0003', ['app_access' => 'dockrent']);
        $user = $this->makeUser($company, 'dr@test.com');

        $this->postJson('/api/v1/auth/login', [
            'login' => 'dr@test.com',
            'password' => 'secret123',
        ])->assertStatus(403);

        $this->postJson('/api/v1/auth/unified-login', [
            'login' => 'dr@test.com',
            'password' => 'secret123',
            'app_context' => 'aqua',
        ])->assertStatus(403);

        $this->assertSame(0, $user->tokens()->count());

        // Unified login in dockrent/unified mode issues exchange_code, NOT an Aqua token
        $uni = $this->postJson('/api/v1/auth/unified-login', [
            'login' => 'dr@test.com',
            'password' => 'secret123',
            'app_context' => 'dockrent',
        ])->assertOk()
            ->assertJsonPath('data.mode', 'single')
            ->assertJsonPath('data.selected_app', 'dockrent');

        $this->assertNull($uni->json('data.token'));
        $this->assertNotEmpty($uni->json('data.exchange_code'));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_both_apps_selection_token_lifecycle_and_revalidation(): void
    {
        $company = $this->makeCompany('CMP-0004', ['app_access' => 'both']);
        $user = $this->makeUser($company, 'both@test.com');

        // 1. Returns selection response with NO Sanctum token issued
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'login' => 'both@test.com',
            'password' => 'secret123',
        ])->assertOk()
            ->assertJsonPath('data.mode', 'select_app')
            ->assertJsonPath('data.available_apps', ['aqua', 'dockrent']);

        $this->assertNull($loginRes->json('data.token'));
        $this->assertSame(0, $user->tokens()->count());

        $selectionToken = $loginRes->json('data.selection_token');

        // 2. Selecting Aqua issues ONLY app:aqua token
        $selectRes = $this->postJson('/api/v1/auth/select-app', [
            'selection_token' => $selectionToken,
            'selected_app' => 'aqua',
        ])->assertOk()
            ->assertJsonPath('data.selected_app', 'aqua');

        $aquaToken = $selectRes->json('data.token');
        $this->assertNotEmpty($aquaToken);
        $this->assertTrue($user->tokens()->first()->can('app:aqua'));
        $this->assertFalse($user->tokens()->first()->can('app:dockrent'));

        // 3. Reused selection token rejected (401)
        $this->postJson('/api/v1/auth/select-app', [
            'selection_token' => $selectionToken,
            'selected_app' => 'aqua',
        ])->assertStatus(401);

        // 4. Invalid selection token rejected (401)
        $this->postJson('/api/v1/auth/select-app', [
            'selection_token' => 'nonexistent-token',
            'selected_app' => 'aqua',
        ])->assertStatus(401);

        // 5. Expired selection token rejected (401)
        $loginRes2 = $this->postJson('/api/v1/auth/login', [
            'login' => 'both@test.com',
            'password' => 'secret123',
        ])->assertOk();
        $expiredToken = $loginRes2->json('data.selection_token');
        CentralAuthChallenge::query()
            ->where('token_hash', hash('sha256', $expiredToken))
            ->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/v1/auth/select-app', [
            'selection_token' => $expiredToken,
            'selected_app' => 'aqua',
        ])->assertStatus(401);

        // 6. App access changed after selection token creation is revalidated (both -> dockrent)
        $loginRes3 = $this->postJson('/api/v1/auth/login', [
            'login' => 'both@test.com',
            'password' => 'secret123',
        ])->assertOk();
        $revokedSelToken = $loginRes3->json('data.selection_token');

        $company->update(['app_access' => 'dockrent']);

        $this->postJson('/api/v1/auth/select-app', [
            'selection_token' => $revokedSelToken,
            'selected_app' => 'aqua',
        ])->assertStatus(403);

        // Existing Aqua token is also blocked on business routes by EnsureCompanyPlanActiveMiddleware
        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->getJson('/api/v1/company/users')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'APP_ACCESS_DENIED');
    }

    public function test_inactive_user_inactive_company_and_dealer_company_restrictions(): void
    {
        $company = $this->makeCompany('CMP-0005', ['app_access' => 'both']);
        $inactiveUser = $this->makeUser($company, 'inactive@test.com', ['is_active' => false]);

        $this->postJson('/api/v1/auth/login', [
            'login' => 'inactive@test.com',
            'password' => 'secret123',
        ])->assertStatus(403);

        $inactiveCompany = $this->makeCompany('CMP-0006', ['status' => 'inactive']);
        $this->makeUser($inactiveCompany, 'inactcomp@test.com');

        $this->postJson('/api/v1/auth/login', [
            'login' => 'inactcomp@test.com',
            'password' => 'secret123',
        ])->assertStatus(403);

        $dealerCompany = Company::create([
            'company_code' => 'DLR-0001',
            'company_type' => 'dealer',
            'owner_company_id' => $company->id,
            'name' => 'Dealer Co',
            'status' => 'active',
        ]);
        $this->makeUser($dealerCompany, 'dealer@test.com');

        $this->postJson('/api/v1/auth/login', [
            'login' => 'dealer@test.com',
            'password' => 'secret123',
        ])->assertStatus(403);
    }

    public function test_internal_exchange_code_single_use_and_hmac_required(): void
    {
        $company = $this->makeCompany('CMP-0007', ['app_access' => 'both']);
        $this->makeUser($company, 'exch@test.com');

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'login' => 'exch@test.com',
            'password' => 'secret123',
        ])->assertOk();

        $sel = $loginRes->json('data.selection_token');

        $exchRes = $this->postJson('/api/v1/auth/select-app', [
            'selection_token' => $sel,
            'selected_app' => 'dockrent',
        ])->assertOk()
            ->assertJsonPath('data.selected_app', 'dockrent');

        $code = $exchRes->json('data.exchange_code');
        $this->assertNotEmpty($code);

        // Unsigned internal call rejected (401)
        $this->postJson('/api/v1/internal/auth/exchange-code', [
            'exchange_code' => $code,
        ])->assertStatus(401);

        // Signed exchange succeeds once
        $payload = ['exchange_code' => $code];
        $this->call(
            'POST',
            '/api/v1/internal/auth/exchange-code',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($this->signedHeaders($payload, 'n-exch-1', '/api/v1/internal/auth/exchange-code')),
            json_encode($payload),
        )->assertOk()
            ->assertJsonPath('data.verified', true)
            ->assertJsonPath('data.identity.email', 'exch@test.com');

        // Reused exchange code rejected (401)
        $this->call(
            'POST',
            '/api/v1/internal/auth/exchange-code',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($this->signedHeaders($payload, 'n-exch-2', '/api/v1/internal/auth/exchange-code')),
            json_encode($payload),
        )->assertStatus(401);
    }

    public function test_superadmin_can_create_and_update_company_app_access(): void
    {
        $superAdmin = User::create([
            'company_id' => null,
            'name' => 'Super Admin',
            'email' => 'sa-ca@test.com',
            'username' => 'sa_ca',
            'password' => Hash::make('secret123'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $createRes = $this->actingAs($superAdmin)->postJson('/api/v1/super-admin/companies', [
            'company_code' => 'CMP-9099',
            'name' => 'Central Auth Co',
            'plan_id' => $this->plan->id,
            'expires_at' => now()->addDays(30)->toDateString(),
            'status' => 'active',
            'app_access' => 'both',
            'admin_name' => 'Central Admin',
            'admin_email' => 'admin-9099@test.com',
            'admin_password' => 'secret123',
        ])->assertStatus(201)
            ->assertJsonPath('data.company.app_access', 'both');

        $companyId = $createRes->json('data.company.id');

        $this->actingAs($superAdmin)->putJson("/api/v1/super-admin/companies/{$companyId}", [
            'name' => 'Central Auth Co',
            'plan_id' => $this->plan->id,
            'status' => 'active',
            'app_access' => 'dockrent',
        ])->assertOk()
            ->assertJsonPath('data.app_access', 'dockrent');
    }

    public function test_profile_routes_enforce_app_access_and_preserve_super_admin(): void
    {
        $aquaCompany = $this->makeCompany('CMP-9101', ['app_access' => 'aqua']);
        $aquaUser = $this->makeUser($aquaCompany, 'prof-aqua@test.com');
        $aquaToken = $aquaUser->createToken('MarinaAquaApp', ['app:aqua'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->getJson('/api/v1/profile')
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->getJson('/api/profile')
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->putJson('/api/v1/profile', [
                'name' => 'Updated Aqua User',
                'email' => 'prof-aqua@test.com',
            ])->assertOk();

        // Switching company to dockrent immediately blocks profile routes with APP_ACCESS_DENIED
        $aquaCompany->update(['app_access' => 'dockrent']);
        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->getJson('/api/v1/profile')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'APP_ACCESS_DENIED');

        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->putJson('/api/v1/profile', [
                'name' => 'Blocked',
                'email' => 'prof-aqua@test.com',
            ])->assertStatus(403)
            ->assertJsonPath('error_code', 'APP_ACCESS_DENIED');

        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->postJson('/api/v1/profile/change-password', [
                'current_password' => 'secret123',
                'new_password' => 'newsecret123',
                'new_password_confirmation' => 'newsecret123',
            ])->assertStatus(403)
            ->assertJsonPath('error_code', 'APP_ACCESS_DENIED');

        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->deleteJson('/api/v1/profile/image')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'APP_ACCESS_DENIED');

        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->getJson('/api/profile')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'APP_ACCESS_DENIED');

        // SuperAdmin profile remains accessible
        $this->app['auth']->forgetGuards();
        $superAdmin = User::create([
            'company_id' => null,
            'name' => 'SA Profile',
            'email' => 'sa-prof@test.com',
            'username' => 'sa_prof',
            'password' => Hash::make('secret123'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);
        $saToken = $superAdmin->createToken('SuperAdminPanel')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$saToken}")
            ->getJson('/api/v1/profile')
            ->assertOk();
    }

    public function test_hmac_canonical_method_path_body_and_nonce_order(): void
    {
        $company = $this->makeCompany('CMP-9102', ['app_access' => 'dockrent']);
        $this->makeUser($company, 'hmac@test.com');

        $payload = ['login' => 'hmac@test.com', 'password' => 'secret123'];
        $sharedNonce = 'nonce-order-test-1';

        // 1. Invalid signature must NOT burn the nonce
        $badHeaders = $this->signedHeaders($payload, $sharedNonce, '/api/v1/internal/auth/verify-credentials');
        $badHeaders['X-Sync-Signature'] = str_repeat('a', 64);

        $this->call(
            'POST',
            '/api/v1/internal/auth/verify-credentials',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($badHeaders),
            json_encode($payload),
        )->assertStatus(401);

        // 2. Signature for wrong path cannot be used on verify-credentials (and does not burn nonce)
        $wrongPathHeaders = $this->signedHeaders($payload, $sharedNonce, '/api/v1/internal/auth/exchange-code');
        $this->call(
            'POST',
            '/api/v1/internal/auth/verify-credentials',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($wrongPathHeaders),
            json_encode($payload),
        )->assertStatus(401);

        // 3. Signature for wrong HTTP method (PUT instead of POST) fails (and does not burn nonce)
        $wrongMethodHeaders = $this->signedHeaders($payload, $sharedNonce, '/api/v1/internal/auth/verify-credentials', 'PUT');
        $this->call(
            'POST',
            '/api/v1/internal/auth/verify-credentials',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($wrongMethodHeaders),
            json_encode($payload),
        )->assertStatus(401);

        // 4. Modified body fails
        $validHeaders = $this->signedHeaders($payload, $sharedNonce, '/api/v1/internal/auth/verify-credentials');
        $tamperedBody = json_encode(['login' => 'hmac@test.com', 'password' => 'wrong']);
        $this->call(
            'POST',
            '/api/v1/internal/auth/verify-credentials',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($validHeaders),
            $tamperedBody,
        )->assertStatus(401);

        // 5. Valid signed request with the SAME nonce still succeeds because invalid attempts did not burn it
        $this->call(
            'POST',
            '/api/v1/internal/auth/verify-credentials',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($validHeaders),
            json_encode($payload),
        )->assertOk()
            ->assertJsonPath('data.verified', true);

        // 6. Replaying the valid signed request with the same nonce is now rejected
        $this->call(
            'POST',
            '/api/v1/internal/auth/verify-credentials',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($validHeaders),
            json_encode($payload),
        )->assertStatus(401);
    }

    public function test_exchange_code_validates_selected_app_and_company_binding(): void
    {
        $companyA = $this->makeCompany('CMP-9103', ['app_access' => 'dockrent']);
        $companyB = $this->makeCompany('CMP-9104', ['app_access' => 'dockrent']);
        $user = $this->makeUser($companyA, 'exchbind@test.com');

        // 1. Exchange challenge with wrong selected_app ('aqua') is rejected
        $wrongAppRaw = 'raw-wrong-app-code-1234567890';
        CentralAuthChallenge::create([
            'type' => 'exchange',
            'token_hash' => hash('sha256', $wrongAppRaw),
            'user_id' => $user->id,
            'company_id' => $companyA->id,
            'selected_app' => 'aqua',
            'expires_at' => now()->addSeconds(60),
        ]);

        $payload1 = ['exchange_code' => $wrongAppRaw];
        $this->call(
            'POST',
            '/api/v1/internal/auth/exchange-code',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($this->signedHeaders($payload1, 'n-bind-1', '/api/v1/internal/auth/exchange-code')),
            json_encode($payload1),
        )->assertStatus(403);

        // 2. Exchange challenge whose user company_id changed since issuance is rejected
        $service = app(\App\Services\CentralAuthService::class);
        $validRaw = $service->createExchangeCode($user, $companyA, 'dockrent');
        $user->update(['company_id' => $companyB->id]);

        $payload2 = ['exchange_code' => $validRaw];
        $this->call(
            'POST',
            '/api/v1/internal/auth/exchange-code',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($this->signedHeaders($payload2, 'n-bind-2', '/api/v1/internal/auth/exchange-code')),
            json_encode($payload2),
        )->assertStatus(403);
    }

    public function test_aqua_token_ability_enforcement_and_legacy_wildcard_compatibility(): void
    {
        $company = $this->makeCompany('CMP-9105', ['app_access' => 'both']);
        $user = $this->makeUser($company, 'ability@test.com');

        // DockRent-scoped token cannot access Aqua tenant APIs
        $dockrentToken = $user->createToken('DockRentOnly', ['app:dockrent'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$dockrentToken}")
            ->getJson('/api/v1/company/users')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'APP_ACCESS_DENIED');

        $this->withHeader('Authorization', "Bearer {$dockrentToken}")
            ->getJson('/api/v1/profile')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'APP_ACCESS_DENIED');

        $this->withHeader('Authorization', "Bearer {$dockrentToken}")
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'APP_ACCESS_DENIED');

        // Aqua-scoped token can access Aqua tenant APIs
        $this->app['auth']->forgetGuards();
        $aquaToken = $user->createToken('MarinaAquaApp', ['app:aqua'])->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$aquaToken}")
            ->getJson('/api/v1/company/users')
            ->assertOk();

        // Legacy wildcard token ['*'] remains compatible
        $this->app['auth']->forgetGuards();
        $legacyToken = $user->createToken('LegacyAquaApp')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$legacyToken}")
            ->getJson('/api/v1/company/users')
            ->assertOk();
    }
}
