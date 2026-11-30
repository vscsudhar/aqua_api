<?php

namespace App\Services\CentralAuth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class DockRentSyncClient
{
    /**
     * Send a signed sync/revocation payload to DockRent API using the exact canonical HMAC format.
     *
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, http_status: ?int, retryable: bool, message: string, data?: array<string, mixed>}
     */
    public function post(string $endpointPath, array $payload): array
    {
        $baseUrl = rtrim((string) config('central_auth.dockrent_base_url', ''), '/');
        $keyId = (string) config('central_auth.internal_key_id', 'current');
        $secrets = config('central_auth.internal_secrets', []);
        $secret = (string) ($secrets[$keyId] ?? '');

        if ($baseUrl === '' || $secret === '') {
            return [
                'ok' => false,
                'http_status' => null,
                'retryable' => true,
                'message' => 'DockRent synchronization endpoint or secret is not configured.',
            ];
        }

        if (! $this->isAllowedUrl($baseUrl)) {
            return [
                'ok' => false,
                'http_status' => null,
                'retryable' => false,
                'message' => 'DockRent synchronization endpoint must use HTTPS.',
            ];
        }

        $url = $baseUrl.'/'.ltrim($endpointPath, '/');
        $normalizedPath = '/'.ltrim((string) (parse_url($url, PHP_URL_PATH) ?: $endpointPath), '/');

        $timestamp = (string) time();
        $nonce = Str::uuid()->toString();
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);

        // Exact canonical format matching DockRent VerifyInternalAuthSignature:
        // METHOD\n/normalized/path\ntimestamp\nnonce\nraw_body
        $canonical = implode("\n", [
            'POST',
            $normalizedPath,
            $timestamp,
            $nonce,
            $rawBody,
        ]);
        $signature = hash_hmac('sha256', $canonical, $secret);

        $timeout = max(2, (int) config('central_auth.timeout_seconds', 10));

        try {
            $response = Http::connectTimeout(min(5, $timeout))
                ->timeout($timeout)
                ->acceptJson()
                ->withHeaders([
                    'X-Sync-Key-Id' => $keyId,
                    'X-Sync-Timestamp' => $timestamp,
                    'X-Sync-Nonce' => $nonce,
                    'X-Sync-Signature' => $signature,
                ])
                ->withBody($rawBody, 'application/json')
                ->post($url);
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'http_status' => null,
                'retryable' => true,
                'message' => 'DockRent API is unreachable.',
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'http_status' => null,
                'retryable' => true,
                'message' => Str::limit('DockRent sync transport error: '.$e->getMessage(), 450),
            ];
        }

        $status = $response->status();
        $json = $response->json();

        if (! $response->successful()) {
            $retryable = $status === 429 || $status >= 500;
            $message = is_array($json) && isset($json['message'])
                ? (string) $json['message']
                : "DockRent returned HTTP {$status}.";

            return [
                'ok' => false,
                'http_status' => $status,
                'retryable' => $retryable,
                'message' => Str::limit($message, 450),
            ];
        }

        $data = is_array($json) ? ($json['data'] ?? []) : [];
        if (! is_array($data) || ! ($data['acknowledged'] ?? false)) {
            return [
                'ok' => false,
                'http_status' => $status,
                'retryable' => true,
                'message' => 'DockRent did not return a valid acknowledgement.',
            ];
        }

        return [
            'ok' => true,
            'http_status' => $status,
            'retryable' => false,
            'message' => (string) ($json['message'] ?? 'Acknowledged by DockRent.'),
            'data' => $data,
        ];
    }

    private function isAllowedUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme === 'https') {
            return true;
        }

        if ($scheme !== 'http' || ! app()->environment(['local', 'testing'])) {
            return false;
        }

        if (! (bool) config('central_auth.allow_local_http', false)) {
            return false;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local');
    }
}
