<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Resources\UserResource;
use App\Services\CentralAuthService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        private readonly CentralAuthService $centralAuthService,
    ) {}

    /**
     * Authenticate user and issue Sanctum token (or app-selection challenge for Both Apps).
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $request->ensureIsNotRateLimited();

        $result = $this->centralAuthService->verifyCredentials(
            (string) $request->input('login'),
            (string) $request->input('password'),
        );

        if (! $result['ok']) {
            if (($result['status'] ?? 401) === 401) {
                $request->hitRateLimiter();
            }

            return $this->errorResponse(
                $result['message'] ?? 'Authentication failed.',
                $result['status'] ?? 401,
                $result['errors'] ?? [],
            );
        }

        $user = $result['user'];
        $company = $result['company'];
        $allowedApps = $result['allowed_apps'];

        if (! in_array('aqua', $allowedApps, true)) {
            return $this->errorResponse(
                'Your company is configured for DockRent App access only. Please log in via the DockRent application.',
                403
            );
        }

        $request->clearRateLimiter();
        $deviceName = $request->input('device_name') ?: 'MarinaAquaApp';

        if ($allowedApps === ['aqua', 'dockrent']) {
            $selectionToken = $this->centralAuthService->createSelectionToken($user, $company, $deviceName);

            return $this->successResponse([
                'mode' => 'select_app',
                'available_apps' => $allowedApps,
                'selection_token' => $selectionToken,
                'user' => new UserResource($user),
            ], 'Please select an application to continue.');
        }

        $token = $user->createToken($deviceName, ['app:aqua'])->plainTextToken;

        return $this->successResponse([
            'token' => $token,
            'user' => new UserResource($user),
        ], 'Logged in successfully.');
    }

    /**
     * Central unified login supporting aqua, dockrent, or unified contexts.
     */
    public function unifiedLogin(LoginRequest $request): JsonResponse
    {
        $request->ensureIsNotRateLimited();

        $appContext = strtolower(trim((string) $request->input('app_context', 'unified')));
        if (! in_array($appContext, ['aqua', 'dockrent', 'unified'], true)) {
            return $this->errorResponse('Invalid app_context.', 422);
        }

        $result = $this->centralAuthService->verifyCredentials(
            (string) $request->input('login'),
            (string) $request->input('password'),
        );

        if (! $result['ok']) {
            if (($result['status'] ?? 401) === 401) {
                $request->hitRateLimiter();
            }

            return $this->errorResponse(
                $result['message'] ?? 'Authentication failed.',
                $result['status'] ?? 401,
                $result['errors'] ?? [],
            );
        }

        $user = $result['user'];
        $company = $result['company'];
        $allowedApps = $result['allowed_apps'];

        if ($appContext !== 'unified' && ! in_array($appContext, $allowedApps, true)) {
            return $this->errorResponse(
                $appContext === 'dockrent'
                    ? 'Your company is configured for Marina Aqua App access only.'
                    : 'Your company is configured for DockRent App access only.',
                403,
            );
        }

        $request->clearRateLimiter();
        $deviceName = $request->input('device_name') ?: 'MarinaAquaApp';

        if ($allowedApps === ['aqua', 'dockrent']) {
            $selectionToken = $this->centralAuthService->createSelectionToken($user, $company, $deviceName);

            return $this->successResponse([
                'mode' => 'select_app',
                'available_apps' => $allowedApps,
                'selection_token' => $selectionToken,
                'user' => new UserResource($user),
            ], 'Please select an application to continue.');
        }

        if ($allowedApps === ['dockrent']) {
            $exchangeCode = $this->centralAuthService->createExchangeCode($user, $company, 'dockrent', $deviceName);

            return $this->successResponse([
                'mode' => 'single',
                'selected_app' => 'dockrent',
                'exchange_code' => $exchangeCode,
                'user' => new UserResource($user),
            ], 'Authenticated for DockRent App.');
        }

        $token = $user->createToken($deviceName, ['app:aqua'])->plainTextToken;

        return $this->successResponse([
            'mode' => 'single',
            'selected_app' => 'aqua',
            'token' => $token,
            'user' => new UserResource($user),
        ], 'Logged in successfully.');
    }

    /**
     * Complete Both-Apps selection using a short-lived, single-use selection token.
     */
    public function selectApp(Request $request): JsonResponse
    {
        $request->validate([
            'selection_token' => ['required', 'string', 'max:128'],
            'selected_app' => ['required', 'string', 'in:aqua,dockrent'],
        ]);

        $result = $this->centralAuthService->consumeSelectionAndIssue(
            (string) $request->input('selection_token'),
            (string) $request->input('selected_app'),
        );

        if (! $result['ok']) {
            return $this->errorResponse(
                $result['message'] ?? 'App selection failed.',
                $result['status'] ?? 401,
            );
        }

        if ($result['selected_app'] === 'aqua') {
            return $this->successResponse([
                'selected_app' => 'aqua',
                'token' => $result['token'],
                'user' => new UserResource($result['user']),
            ], 'Logged in to Marina Aqua successfully.');
        }

        return $this->successResponse([
            'selected_app' => 'dockrent',
            'exchange_code' => $result['exchange_code'],
            'user' => new UserResource($result['user']),
        ], 'DockRent App selected.');
    }

    /**
     * Retrieve the currently authenticated user.
     */
    public function me(Request $request): JsonResponse
    {
        return $this->successResponse(
            new UserResource($request->user()),
            'User profile retrieved successfully.'
        );
    }

    /**
     * Revoke the current access token.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return $this->successResponse(
            null,
            'Logged out successfully.'
        );
    }

    /**
     * Change password for the authenticated user.
     */
    public function updatePassword(ResetPasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! Hash::check($request->input('current_password'), $user->password)) {
            return $this->errorResponse(
                'The current password does not match.',
                422,
                ['current_password' => ['The provided current password is incorrect.']]
            );
        }

        $user->update([
            'password' => Hash::make($request->input('new_password')),
        ]);

        return $this->successResponse(
            null,
            'Password changed successfully.'
        );
    }
}