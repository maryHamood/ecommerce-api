<?php

namespace App\Services\RabbitMQ\Handlers;

use App\Models\ProcessedEvent;
use App\Models\RealtimeEvent;
use Illuminate\Support\Facades\DB;

class OrderCreatedAdminHandler
{
    public function handle(string $eventId, array $payload): void
    {
        $inbox = DB::transaction(function () use ($eventId) {
            $record = ProcessedEvent::firstOrCreate(
                ['consumer_name' => 'admin', 'event_id' => $eventId],
                [
                    'status' => 'processing',
                    'attempts' => 1,
                    'lease_expires_at' => now()->addMinutes(5),
                ]
            );

            if ($record->wasRecentlyCreated === false) {
                $record = ProcessedEvent::where('consumer_name', 'admin')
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

        if ($orderId <= 0) {
            $inbox->update([
                'status' => 'failed',
                'lease_expires_at' => null,
                'last_error' => 'Invalid order ID.',
            ]);

            throw new \RuntimeException('Invalid order ID.');
        }

        DB::transaction(function () use ($inbox, $eventId, $orderId) {
            RealtimeEvent::firstOrCreate(
                ['event_id' => $eventId],
                [
                    'event_type' => 'order.created',
                    'order_id' => $orderId,
                    'user_id' => null,
                    'payload' => ['order_id' => $orderId],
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
