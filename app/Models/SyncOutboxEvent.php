<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncOutboxEvent extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'event_id',
        'event_type',
        'endpoint_path',
        'aggregate_type',
        'aggregate_id',
        'payload',
        'payload_hash',
        'is_strict_blocking',
        'status',
        'attempt_count',
        'max_attempts',
        'next_retry_at',
        'last_http_status',
        'last_error',
        'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'is_strict_blocking' => 'boolean',
            'attempt_count' => 'integer',
            'max_attempts' => 'integer',
            'last_http_status' => 'integer',
            'next_retry_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }
}
