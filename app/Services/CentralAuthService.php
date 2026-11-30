<?php

namespace App\Services;

use App\Models\CentralAuthChallenge;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CentralAuthService
{
    /**
     * Verify user credentials, active status, company status, and dealer restrictions.
     *
     * @return array{ok: bool, status?: int, message?: string, errors?: array<string, list<string>>, user?: User, company?: ?Company, allowed_apps?: list<string>}
     */
    public function verifyCredentials(string $login, string $password): array
    {
        $normalized = trim($login);

        $user = User::withoutGlobalScopes()
            ->where('email', $normalized)
            ->orWhere('username', $normalized)
            ->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'Invalid email/username or password.',
                'errors' => ['credentials' => ['The provided credentials do not match our records.']],
            ];
        }

        return $this->validateUserAndCompany($user);
    }

    /**
     * Re-validate user and company active status, dealer restrictions, and allowed apps.
     *
     * @return array{ok: bool, status?: int, message?: string, user?: User, company?: ?Company, allowed_apps?: list<string>}
     */
    public function validateUserAndCompany(User $user): array
    {
        if (! $user->is_active) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Your account has been deactivated. Please contact administration.',
            ];
        }

        $company = null;
        if ($user->company_id) {
            $company = Company::find($user->company_id);
            if ($company && $company->isDealerCompany()) {
                return [
                    'ok' => false,
                    'status' => 403,
                    'message' => 'Dealer client companies are not permitted to log in directly.',
                ];
            }
            if ($company && $company->status !== 'active') {
                return [
                    'ok' => false,
                    'status' => 403,
                    'message' => 'Your company account is currently inactive. Please contact administration.',
                ];
            }
        }

        $allowedApps = $company ? $company->allowedApps() : ['aqua'];

        return [
            'ok' => true,
            'user' => $user,
            'company' => $company,
            'allowed_apps' => $allowedApps,
        ];
    }

    public function createSelectionToken(User $user, ?Company $company, string $deviceName = 'MarinaAquaApp'): string
    {
        $raw = Str::random(64);
        $ttl = max(30, (int) config('central_auth.selection_ttl_seconds', 120));

        CentralAuthChallenge::create([
            'type' => 'selection',
            'token_hash' => hash('sha256', $raw),
            'user_id' => $user->id,
            'company_id' => $company?->id,
            'device_name' => $deviceName,
            'expires_at' => now()->addSeconds($ttl),
        ]);

        return $raw;
    }

    public function createExchangeCode(User $user, ?Company $company, string $selectedApp = 'dockrent', string $deviceName = 'DockRentApp'): string
    {
        $raw = Str::random(64);
        $ttl = max(15, (int) config('central_auth.exchange_ttl_seconds', 60));

        CentralAuthChallenge::create([
            'type' => 'exchange',
            'token_hash' => hash('sha256', $raw),
            'user_id' => $user->id,
            'company_id' => $company?->id,
            'selected_app' => $selectedApp,
            'device_name' => $deviceName,
            'expires_at' => now()->addSeconds($ttl),
        ]);

        return $raw;
    }

    /**
     * Atomically consume a single-use selection token and re-validate user, company, and app_access.
     *
     * @return array{ok: bool, status?: int, message?: string, user?: User, company?: ?Company, selected_app?: string, token?: string, exchange_code?: string}
     */
    public function consumeSelectionAndIssue(string $rawSelectionToken, string $selectedApp): array
    {
        $hash = hash('sha256', $rawSelectionToken);
        $challenge = CentralAuthChallenge::query()
            ->where('token_hash', $hash)
            ->where('type', 'selection')
            ->first();

        if (! $challenge) {
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'Invalid selection token.',
            ];
        }

        $affected = CentralAuthChallenge::query()
            ->whereKey($challenge->id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->update(['consumed_at' => now()]);

        if ($affected !== 1) {
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'Selection token has expired or already been used.',
            ];
        }

        $user = User::withoutGlobalScopes()->find($challenge->user_id);
        if (! $user) {
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'User account not found.',
            ];
        }

        $check = $this->validateUserAndCompany($user);
        if (! $check['ok']) {
            return $check;
        }

        /** @var ?Company $company */
        $company = $check['company'];
        $allowedApps = $check['allowed_apps'];

        if (! in_array($selectedApp, $allowedApps, true)) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => $selectedApp === 'dockrent'
                    ? 'Your company is configured for Marina Aqua App access only.'
                    : 'Your company is configured for DockRent App access only.',
            ];
        }

        $deviceName = $challenge->device_name ?: ($selectedApp === 'aqua' ? 'MarinaAquaApp' : 'DockRentApp');

        if ($selectedApp === 'aqua') {
            $token = $user->createToken($deviceName, ['app:aqua'])->plainTextToken;

            return [
                'ok' => true,
                'selected_app' => 'aqua',
                'user' => $user,
                'company' => $company,
                'token' => $token,
            ];
        }

        $exchangeCode = $this->createExchangeCode($user, $company, 'dockrent', $deviceName);

        return [
            'ok' => true,
            'selected_app' => 'dockrent',
            'user' => $user,
            'company' => $company,
            'exchange_code' => $exchangeCode,
        ];
    }

    /**
     * Atomically consume a single-use exchange code for DockRent server-to-server verification.
     *
     * @return array{ok: bool, status?: int, message?: string, identity?: array<string, mixed>}
     */
    public function consumeExchangeCode(string $rawCode): array
    {
        $hash = hash('sha256', $rawCode);
        $challenge = CentralAuthChallenge::query()
            ->where('token_hash', $hash)
            ->where('type', 'exchange')
            ->first();

        if (! $challenge) {
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'Invalid exchange code.',
            ];
        }

        $affected = CentralAuthChallenge::query()
            ->whereKey($challenge->id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->update(['consumed_at' => now()]);

        if ($affected !== 1) {
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'Exchange code has expired or already been used.',
            ];
        }

        if ($challenge->type !== 'exchange' || $challenge->selected_app !== 'dockrent') {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Exchange code is not valid for DockRent App.',
            ];
        }

        $user = User::withoutGlobalScopes()->find($challenge->user_id);
        if (! $user || (int) $challenge->user_id !== (int) $user->id) {
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'User account not found.',
            ];
        }

        $check = $this->validateUserAndCompany($user);
        if (! $check['ok']) {
            return $check;
        }

        /** @var ?Company $company */
        $company = $check['company'];
        $challengeCompanyId = $challenge->company_id !== null ? (int) $challenge->company_id : null;
        $currentCompanyId = $company?->id !== null ? (int) $company->id : null;

        if ($challengeCompanyId !== $currentCompanyId) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'User company context has changed. Please log in again.',
            ];
        }

        if (! in_array('dockrent', $check['allowed_apps'], true)) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Your company is configured for Marina Aqua App access only.',
            ];
        }

        return [
            'ok' => true,
            'identity' => [
                'external_user_id' => $user->id,
                'external_company_id' => $company?->id,
                'external_company_code' => $company?->company_code,
                'name' => $user->name,
                'email' => $user->email,
                'username' => $user->username,
                'role' => $user->role,
                'app_access' => $company?->resolvedAppAccess() ?? 'aqua',
            ],
        ];
    }
}
