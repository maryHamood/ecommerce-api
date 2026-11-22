<?php

namespace App\Services\RabbitMQ\Handlers;

use App\Mail\OrderConfirmationMail;
use App\Models\Order;
use App\Models\ProcessedEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class OrderCreatedEmailHandler
{
    public function handle(string $eventId, array $payload): void
    {
        $inbox = DB::transaction(function () use ($eventId) {
            $record = ProcessedEvent::firstOrCreate(
                ['consumer_name' => 'email', 'event_id' => $eventId],
                [
                    'status' => 'processing',
                    'attempts' => 1,
                    'lease_expires_at' => now()->addSeconds(30),
                ]
            );

            if ($record->wasRecentlyCreated === false) {
                $record = ProcessedEvent::where('consumer_name', 'email')
                    ->where('event_id', $eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (in_array($record->status, ['completed', 'sent'], true)) {
                    if ($record->status === 'sent') {
                        $record->update([
                            'status' => 'completed',
                            'processed_at' => now(),
                            'lease_expires_at' => null,
                            'last_error' => null,
                        ]);
                    }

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
                    'lease_expires_at' => now()->addSeconds(30),
                    'last_error' => null,
                ]);
            }

            return $record;
        });

        if ($inbox === null) {
            return;
        }

        $orderId = $payload['order_id'] ?? null;

        if (!$orderId) {
            $this->markFailed($inbox, 'Order ID is missing from the event payload.');
            throw new RuntimeException('Order ID is missing from the event payload.');
        }

        $order = Order::with(['user', 'items.product'])->find($orderId);

        if (!$order) {
            $this->markFailed($inbox, "Order {$orderId} was not found.");
            throw new RuntimeException("Order {$orderId} was not found.");
        }

        if (!$order->user || !$order->user->email) {
            $this->markFailed($inbox, "Order {$orderId} has no customer email.");
            throw new RuntimeException("Order {$orderId} has no customer email.");
        }

        try {
            Mail::to($order->user->email)
                ->send(new OrderConfirmationMail($order, $eventId));

            $inbox->update([
                'status' => 'sent',
                'lease_expires_at' => null,
                'last_error' => null,
            ]);
        } catch (\Throwable $exception) {
            $this->markFailed($inbox, $exception->getMessage());
            throw $exception;
        }

        $inbox->update([
            'status' => 'completed',
            'processed_at' => now(),
            'lease_expires_at' => null,
            'last_error' => null,
        ]);
    }

    private function markFailed(ProcessedEvent $inbox, string $error): void
    {
        $inbox->update([
            'status' => 'failed',
            'lease_expires_at' => null,
            'last_error' => substr($error, 0, 60000),
        ]);
    }
}
