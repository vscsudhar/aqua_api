<?php

namespace App\Services\CentralAuth;

use App\Jobs\DeliverDockRentSyncEventJob;
use App\Models\Company;
use App\Models\SyncOutboxEvent;
use App\Models\User;
use Illuminate\Support\Str;

class DockRentSyncService
{
    public function __construct(
        private readonly DockRentSyncClient $client,
    ) {}

    public function isConfigured(): bool
    {
        return trim((string) config('central_auth.dockrent_base_url', '')) !== '';
    }

    public function recordCompanySync(Company $company, bool $strictBlocking = false): SyncOutboxEvent
    {
        return $this->recordOutboxEvent(
            eventType: 'company.sync',
            endpointPath: '/api/v1/internal/sync/company',
            payload: [
                'external_company_id' => $company->id,
                'external_company_code' => $company->company_code,
                'name' => $company->name,
                'email' => $company->email,
                'phone' => $company->phone,
                'address' => $company->address,
                'gst_number' => $company->gstin,
                'is_active' => $company->status === 'active',
                'app_access' => $company->resolvedAppAccess(),
            ],
            aggregateType: 'company',
            aggregateId: $company->id,
            strictBlocking: $strictBlocking,
        );
    }

    public function recordUserSync(User $user, bool $strictBlocking = false): SyncOutboxEvent
    {
        return $this->recordOutboxEvent(
            eventType: 'user.sync',
            endpointPath: '/api/v1/internal/sync/user',
            payload: [
                'external_user_id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'username' => $user->username,
                'is_active' => (bool) $user->is_active,
                'external_company_id' => $user->company_id,
                'role' => $this->mapRoleForDockRent($user->role),
            ],
            aggregateType: 'user',
            aggregateId: $user->id,
            strictBlocking: $strictBlocking,
        );
    }

    public function recordMembershipSync(
        int $externalCompanyId,
        int $externalUserId,
        string $action = 'upsert',
        bool $isActive = true,
        ?string $role = null,
        bool $strictBlocking = false,
    ): SyncOutboxEvent {
        $payload = [
            'external_company_id' => $externalCompanyId,
            'external_user_id' => $externalUserId,
            'action' => $action,
            'is_active' => $isActive,
        ];

        if ($role !== null) {
            $payload['role'] = $this->mapRoleForDockRent($role);
        }

        return $this->recordOutboxEvent(
            eventType: 'membership.sync',
            endpointPath: '/api/v1/internal/sync/membership',
            payload: $payload,
            aggregateType: 'user',
            aggregateId: $externalUserId,
            strictBlocking: $strictBlocking,
        );
    }

    public function recordRevocation(
        string $reason,
        ?int $externalCompanyId = null,
        ?int $externalUserId = null,
        ?string $appAccess = null,
    ): SyncOutboxEvent {
        $payload = array_filter([
            'reason' => $reason,
            'external_company_id' => $externalCompanyId,
            'external_user_id' => $externalUserId,
            'app_access' => $appAccess,
        ], fn ($v) => $v !== null);

        return $this->recordOutboxEvent(
            eventType: 'access.revoke',
            endpointPath: '/api/v1/internal/sync/revoke',
            payload: $payload,
            aggregateType: $externalCompanyId !== null ? 'company' : 'user',
            aggregateId: $externalCompanyId ?? $externalUserId,
            strictBlocking: true,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordOutboxEvent(
        string $eventType,
        string $endpointPath,
        array $payload,
        ?string $aggregateType = null,
        ?int $aggregateId = null,
        bool $strictBlocking = false,
    ): SyncOutboxEvent {
        $eventId = Str::uuid()->toString();
        $fullPayload = array_merge(['event_id' => $eventId], $payload);
        $raw = json_encode($fullPayload, JSON_THROW_ON_ERROR);

        return SyncOutboxEvent::query()->create([
            'event_id' => $eventId,
            'event_type' => $eventType,
            'endpoint_path' => $endpointPath,
            'aggregate_type' => $aggregateType,
            'aggregate_id' => $aggregateId,
            'payload' => $fullPayload,
            'payload_hash' => hash('sha256', $raw),
            'is_strict_blocking' => $strictBlocking,
            'status' => SyncOutboxEvent::STATUS_PENDING,
            'attempt_count' => 0,
            'max_attempts' => max(1, (int) config('central_auth.sync_max_attempts', 5)),
        ]);
    }

    public function dispatchAfterCommit(SyncOutboxEvent $event): void
    {
        if (! $this->isConfigured() || $event->is_strict_blocking) {
            return;
        }

        DeliverDockRentSyncEventJob::dispatch($event->id)->afterCommit();
    }

    /**
     * Strictly deliver a revocation/sync event and wait for DockRent acknowledgement.
     * Must only be called AFTER the source DB transaction commits.
     *
     * @return array{ok: bool, status: int, message: string, event_id: string}
     */
    public function deliverBlocking(SyncOutboxEvent $event): array
    {
        $attempt = $event->attempt_count + 1;
        $event->update([
            'status' => SyncOutboxEvent::STATUS_PROCESSING,
            'attempt_count' => $attempt,
        ]);

        $res = $this->client->post($event->endpoint_path, $event->payload);

        if ($res['ok']) {
            $event->update([
                'status' => SyncOutboxEvent::STATUS_DELIVERED,
                'last_http_status' => $res['http_status'],
                'last_error' => null,
                'next_retry_at' => null,
                'delivered_at' => now(),
            ]);

            return [
                'ok' => true,
                'status' => 200,
                'message' => $res['message'],
                'event_id' => $event->event_id,
            ];
        }

        $retryable = (bool) ($res['retryable'] ?? false) && $attempt < $event->max_attempts;
        $delaySeconds = $retryable ? $this->backoffSeconds($attempt) : null;

        $event->update([
            'status' => $retryable ? SyncOutboxEvent::STATUS_PENDING : SyncOutboxEvent::STATUS_FAILED,
            'last_http_status' => $res['http_status'],
            'last_error' => $res['message'],
            'next_retry_at' => $delaySeconds !== null ? now()->addSeconds($delaySeconds) : null,
        ]);

        if ($retryable) {
            DeliverDockRentSyncEventJob::dispatch($event->id)->delay(now()->addSeconds($delaySeconds));
        }

        $httpStatus = $res['http_status'] ?? 503;

        return [
            'ok' => false,
            'status' => $httpStatus >= 500 || $httpStatus === null ? 503 : $httpStatus,
            'message' => 'DockRent synchronization failed: '.$res['message'],
            'event_id' => $event->event_id,
        ];
    }

    /**
     * @return array{ok: bool, should_retry: bool, delay_seconds: int}
     */
    public function deliverAsync(int $outboxEventId): array
    {
        $event = SyncOutboxEvent::query()->find($outboxEventId);
        if (! $event || in_array($event->status, [SyncOutboxEvent::STATUS_DELIVERED, SyncOutboxEvent::STATUS_FAILED], true)) {
            return ['ok' => true, 'should_retry' => false, 'delay_seconds' => 0];
        }

        $attempt = $event->attempt_count + 1;
        $event->update([
            'status' => SyncOutboxEvent::STATUS_PROCESSING,
            'attempt_count' => $attempt,
        ]);

        $res = $this->client->post($event->endpoint_path, $event->payload);

        if ($res['ok']) {
            $event->update([
                'status' => SyncOutboxEvent::STATUS_DELIVERED,
                'last_http_status' => $res['http_status'],
                'last_error' => null,
                'next_retry_at' => null,
                'delivered_at' => now(),
            ]);

            return ['ok' => true, 'should_retry' => false, 'delay_seconds' => 0];
        }

        $shouldRetry = (bool) ($res['retryable'] ?? false) && $attempt < $event->max_attempts;
        $delaySeconds = $shouldRetry ? $this->backoffSeconds($attempt) : 0;

        $event->update([
            'status' => $shouldRetry ? SyncOutboxEvent::STATUS_PENDING : SyncOutboxEvent::STATUS_FAILED,
            'last_http_status' => $res['http_status'],
            'last_error' => $res['message'],
            'next_retry_at' => $shouldRetry ? now()->addSeconds($delaySeconds) : null,
        ]);

        return [
            'ok' => false,
            'should_retry' => $shouldRetry,
            'delay_seconds' => $delaySeconds,
        ];
    }

    private function backoffSeconds(int $attempt): int
    {
        return min(300, (int) (5 * (2 ** max(0, $attempt - 1))));
    }

    private function mapRoleForDockRent(?string $role): string
    {
        return match (strtolower(trim((string) $role))) {
            'admin' => 'admin',
            'manager' => 'manager',
            'accountant' => 'accountant',
            default => 'staff',
        };
    }
}
