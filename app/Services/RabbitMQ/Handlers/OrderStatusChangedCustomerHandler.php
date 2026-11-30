<?php

namespace App\Services\RabbitMQ\Handlers;

use App\Models\ProcessedEvent;
use App\Models\RealtimeEvent;
use Illuminate\Support\Facades\DB;

class OrderStatusChangedCustomerHandler
{
    public function handle(
        string $eventId,
        array $payload,
        string $correlationId
    ): void {
        $inbox = DB::transaction(function () use ($eventId) {
            $record = ProcessedEvent::firstOrCreate(
                ['consumer_name' => 'customer', 'event_id' => $eventId],
                [
                    'status' => 'processing',
                    'attempts' => 1,
                    'lease_expires_at' => now()->addMinutes(5),
                ]
            );

            if ($record->wasRecentlyCreated === false) {
                $record = ProcessedEvent::where('consumer_name', 'customer')
                    ->where('event_id', $eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($record->status === 'completed') {
                    return null;
                }

                $leaseExpired = $record->lease_expires_at === null
                    || $record->lease_expires_at->lte(now());

                if (! $leaseExpired) {
                    return null;
                }

                $record->update([
                    'status' => 'processing',
                    'attempts' => $record->attempts + 1,
                    'lease_expires_at' => now()->addMinutes(5),
                    'last_error' => null,
                ]);
            }

            return $record;
        });

        if ($inbox === null) {
            return;
        }

        $orderId = (int) ($payload['order_id'] ?? 0);
        $userId = (int) ($payload['user_id'] ?? 0);
        $status = $payload['status'] ?? null;

        if ($orderId <= 0 || $userId <= 0 || !is_string($status)) {
            $inbox->update([
                'status' => 'failed',
                'lease_expires_at' => null,
                'last_error' => 'Invalid order status event payload.',
            ]);

            throw new \RuntimeException('Invalid order status event payload.');
        }

        DB::transaction(function () use (
            $inbox,
            $eventId,
            $orderId,
            $userId,
            $status,
            $correlationId
        ) {
            RealtimeEvent::firstOrCreate(
                ['event_id' => $eventId],
                [
                    'event_type' => 'order.status_changed',
                    'correlation_id' => $correlationId,
                    'order_id' => $orderId,
                    'user_id' => $userId,
                    'payload' => [
                        'order_id' => $orderId,
                        'status' => $status,
                    ],
                ]
            );

            $inbox->update([
                'status' => 'completed',
                'processed_at' => now(),
                'lease_expires_at' => null,
                'last_error' => null,
            ]);
        });
    }
}
