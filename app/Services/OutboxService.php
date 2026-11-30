<?php

namespace App\Services;

use App\Models\OutboxMessage;
use Illuminate\Support\Str;

class OutboxService
{
    public function record(
        string $eventType,
        string $aggregateType,
        int $aggregateId,
        array $payload
    ): OutboxMessage {
        $correlationId = null;

        if (app()->bound('request')) {
            $correlationId = app('request')
                ->attributes
                ->get('correlation_id');
        }

        if (
            !is_string($correlationId) ||
            !preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $correlationId)
        ) {
            $correlationId = (string) Str::uuid();
        }

        return OutboxMessage::create([
            'event_id' => (string) Str::uuid(),
            'event_type' => $eventType,
            'aggregate_type' => $aggregateType,
            'aggregate_id' => $aggregateId,
            'correlation_id' => $correlationId,
            'payload' => $payload,
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => now(),
        ]);
    }
}
