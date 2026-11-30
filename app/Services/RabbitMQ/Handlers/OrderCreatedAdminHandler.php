<?php

namespace App\Services\RabbitMQ\Handlers;

use App\Models\ProcessedEvent;
use App\Models\RealtimeEvent;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class OrderCreatedAdminHandler
{
    public function handle(
        string $eventId,
        array $payload,
        string $correlationId
    ): void {
        $orderId = (int) ($payload['order_id'] ?? 0);

        if ($orderId <= 0) {
            throw new RuntimeException(
                'Invalid order_id in OrderCreated admin event'
            );
        }

        DB::transaction(function () use (
            $eventId,
            $orderId,
            $correlationId
        ): void {
            $inbox = ProcessedEvent::firstOrCreate(
                [
                    'consumer_name' => 'admin',
                    'event_id' => $eventId,
                ],
                [
                    'status' => 'processing',
                    'attempts' => 1,
                    'lease_expires_at' => now()->addMinutes(5),
                ]
            );

            if (!$inbox->wasRecentlyCreated) {
                $inbox = ProcessedEvent::where(
                    'consumer_name',
                    'admin'
                )
                    ->where('event_id', $eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($inbox->status === 'completed') {
                    return;
                }

                $inbox->update([
                    'status' => 'processing',
                    'attempts' => $inbox->attempts + 1,
                    'lease_expires_at' => now()->addMinutes(5),
                    'last_error' => null,
                ]);
            }

            RealtimeEvent::firstOrCreate(
                [
                    'event_id' => $eventId,
                ],
                [
                    'event_type' => 'order.created',
                    'correlation_id' => $correlationId,
                    'order_id' => $orderId,
                    'user_id' => null,
                    'payload' => [
                        'order_id' => $orderId,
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
