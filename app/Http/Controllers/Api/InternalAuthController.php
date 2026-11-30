<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CentralAuthService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InternalAuthController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        private readonly CentralAuthService $centralAuthService,
    ) {}

    /**
     * Central credential verification for DockRent API (server-to-server, HMAC-signed).
     * Never returns passwords, password hashes, or Sanctum tokens.
     */
    public function verifyCredentials(Request $request): JsonResponse
    {
        $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $result = $this->centralAuthService->verifyCredentials(
            (string) $request->input('login'),
            (string) $request->input('password'),
        );

        if (! $result['ok']) {
            return $this->errorResponse(
                $result['message'] ?? 'Invalid credentials.',
                $result['status'] ?? 401,
            );
        }

        $user = $result['user'];
        $company = $result['company'];
        $allowedApps = $result['allowed_apps'];

        if (! in_array('dockrent', $allowedApps, true)) {
            return $this->errorResponse(
                'Your company is configured for Marina Aqua App access only.',
                403,
            );
        }

        if ($allowedApps === ['aqua', 'dockrent']) {
            $selectionToken = $this->centralAuthService->createSelectionToken(
                $user,
                $company,
                (string) ($request->input('device_name') ?: 'DockRentApp'),
            );

            return $this->successResponse([
                'verified' => true,
                'mode' => 'select_app',
                'available_apps' => $allowedApps,
                'selection_token' => $selectionToken,
                'identity' => [
                    'external_user_id' => $user->id,
                    'external_company_id' => $company?->id,
                    'external_company_code' => $company?->company_code,
                    'name' => $user->name,
                    'email' => $user->email,
                    'username' => $user->username,
                    'role' => $user->role,
                    'app_access' => $company?->resolvedAppAccess() ?? 'both',
                ],
            ], 'App selection required.');
        }

        return $this->successResponse([
            'verified' => true,
            'mode' => 'single',
            'selected_app' => 'dockrent',
            'identity' => [
                'external_user_id' => $user->id,
                'external_company_id' => $company?->id,
                'external_company_code' => $company?->company_code,
                'name' => $user->name,
                'email' => $user->email,
                'username' => $user->username,
                'role' => $user->role,
                'app_access' => $company?->resolvedAppAccess() ?? 'dockrent',
            ],
        ], 'Credentials verified.');
    }

    /**
     * Consume a single-use exchange code for DockRent server-to-server token issuance.
     */
    public function exchangeCode(Request $request): JsonResponse
    {
        $request->validate([
            'exchange_code' => ['required', 'string', 'max:128'],
        ]);

        $result = $this->centralAuthService->consumeExchangeCode(
            (string) $request->input('exchange_code'),
        );

        if (! $result['ok']) {
            return $this->errorResponse(
                $result['message'] ?? 'Invalid or expired exchange code.',
                $result['status'] ?? 401,
            );
        }

        return $this->successResponse([
            'verified' => true,
            'identity' => $result['identity'],
        ], 'Exchange code verified.');
    }
}
