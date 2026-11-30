<?php

namespace App\Services\RabbitMQ\Handlers;

use App\Models\Order;
use App\Models\ProcessedEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use App\Mail\OrderConfirmationMail;
use Throwable;

class OrderCreatedEmailHandler
{
    public function handle(
        string $eventId,
        array $payload,
        string $correlationId
    ): void {
        $inbox = DB::transaction(function () use ($eventId) {
            $record = ProcessedEvent::firstOrCreate(
                [
                    'consumer_name' => 'email',
                    'event_id' => $eventId,
                ],
                [
                    'status' => 'processing',
                    'attempts' => 1,
                    'lease_expires_at' => now()->addMinutes(5),
                ]
            );

            if (!$record->wasRecentlyCreated) {
                $record = ProcessedEvent::where(
                    'consumer_name',
                    'email'
                )
                    ->where('event_id', $eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($record->status === 'completed') {
                    return null;
                }

                $leaseExpired = $record->lease_expires_at === null
                    || $record->lease_expires_at->lte(now());

                if (!$leaseExpired) {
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

        try {
            $orderId = (int) ($payload['order_id'] ?? 0);

            if ($orderId <= 0) {
                throw new \RuntimeException(
                    'Invalid order_id in OrderCreated email event'
                );
            }

            $order = Order::with(['user', 'items.product'])
                ->find($orderId);

            if (!$order) {
                throw new \RuntimeException(
                    "Order {$orderId} not found"
                );
            }

            if (!$order->user || !$order->user->email) {
                throw new \RuntimeException(
                    "Order {$orderId} has no customer email"
                );
            }

            Mail::to($order->user->email)
                ->send(new OrderConfirmationMail($order));

            $inbox->update([
                'status' => 'completed',
                'processed_at' => now(),
                'lease_expires_at' => null,
                'last_error' => null,
            ]);
        } catch (Throwable $e) {
            $inbox->update([
                'status' => 'failed',
                'lease_expires_at' => null,
                'last_error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
