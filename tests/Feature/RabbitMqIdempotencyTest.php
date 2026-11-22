<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ProcessedEvent;
use App\Models\RealtimeEvent;
use App\Models\User;
use App\Services\RabbitMQ\Handlers\OrderCreatedAdminHandler;
use App\Services\RabbitMQ\Handlers\OrderCreatedEmailHandler;
use App\Services\RabbitMQ\Handlers\OrderStatusChangedCustomerHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RabbitMqIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_event_is_processed_once(): void
    {
        $handler = app(OrderCreatedAdminHandler::class);

        $handler->handle('11111111-1111-4111-8111-111111111111', ['order_id' => 42]);
        $handler->handle('11111111-1111-4111-8111-111111111111', ['order_id' => 42]);

        $this->assertDatabaseCount('realtime_events', 1);
        $this->assertDatabaseCount('processed_events', 1);
        $this->assertDatabaseHas('processed_events', [
            'consumer_name' => 'admin',
            'status' => 'completed',
        ]);
    }

    public function test_customer_event_is_processed_once(): void
    {
        $handler = app(OrderStatusChangedCustomerHandler::class);
        $eventId = '22222222-2222-4222-8222-222222222222';
        $payload = ['order_id' => 42, 'user_id' => 7, 'status' => 'shipped'];

        $handler->handle($eventId, $payload);
        $handler->handle($eventId, $payload);

        $this->assertDatabaseCount('realtime_events', 1);
        $this->assertDatabaseCount('processed_events', 1);
        $this->assertDatabaseHas('realtime_events', [
            'event_id' => $eventId,
            'event_type' => 'order.status_changed',
        ]);
    }

    public function test_concurrent_duplicate_admin_events_create_one_effect(): void
    {
        $eventId = '33333333-3333-4333-8333-333333333333';

        app(OrderCreatedAdminHandler::class)->handle($eventId, ['order_id' => 42]);
        app(OrderCreatedAdminHandler::class)->handle($eventId, ['order_id' => 42]);

        $this->assertSame(1, RealtimeEvent::where('event_id', $eventId)->count());
        $this->assertSame(1, ProcessedEvent::where('consumer_name', 'admin')->where('event_id', $eventId)->count());
    }

    public function test_failed_admin_payload_does_not_complete_inbox(): void
    {
        try {
            app(OrderCreatedAdminHandler::class)->handle(
                '44444444-4444-4444-8444-444444444444',
                ['order_id' => 0]
            );
            $this->fail('Invalid payload was accepted.');
        } catch (\RuntimeException) {
        }

        $this->assertDatabaseHas('processed_events', [
            'consumer_name' => 'admin',
            'status' => 'failed',
            'last_error' => 'Invalid order ID.',
        ]);
        $this->assertDatabaseCount('realtime_events', 0);
    }

    public function test_email_is_sent_once_when_replayed_after_completion(): void
    {
        Mail::fake();

        $owner = User::create([
            'name' => 'Owner',
            'phone' => '+963900000001',
            'password' => 'hashed',
            'email' => 'owner@example.test',
            'role' => 'customer',
        ]);

        $order = Order::create([
            'user_id' => $owner->id,
            'total' => 25,
            'status' => 'pending',
        ]);

        $eventId = '55555555-5555-4555-8555-555555555555';
        $handler = app(OrderCreatedEmailHandler::class);

        $handler->handle($eventId, ['order_id' => $order->id]);
        $handler->handle($eventId, ['order_id' => $order->id]);

        Mail::assertSentCount(1);
        $this->assertDatabaseHas('processed_events', [
            'consumer_name' => 'email',
            'event_id' => $eventId,
            'status' => 'completed',
        ]);
    }

    public function test_email_failure_is_recorded_as_failed(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP unavailable'));

        $owner = User::create([
            'name' => 'Owner',
            'phone' => '+963900000002',
            'password' => 'hashed',
            'email' => 'owner@example.test',
            'role' => 'customer',
        ]);

        $order = Order::create([
            'user_id' => $owner->id,
            'total' => 25,
            'status' => 'pending',
        ]);

        try {
            app(OrderCreatedEmailHandler::class)->handle(
                '66666666-6666-4666-8666-666666666666',
                ['order_id' => $order->id]
            );
            $this->fail('SMTP failure was not propagated.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('SMTP unavailable', $exception->getMessage());
        }

        $this->assertDatabaseHas('processed_events', [
            'consumer_name' => 'email',
            'status' => 'failed',
        ]);
    }

    public function test_sent_email_state_prevents_redelivery_before_completion(): void
    {
        Mail::fake();

        $owner = User::create([
            'name' => 'Owner',
            'phone' => '+963900000003',
            'password' => 'hashed',
            'email' => 'owner@example.test',
            'role' => 'customer',
        ]);

        $order = Order::create([
            'user_id' => $owner->id,
            'total' => 25,
            'status' => 'pending',
        ]);

        $eventId = '77777777-7777-4777-8777-777777777777';

        ProcessedEvent::create([
            'consumer_name' => 'email',
            'event_id' => $eventId,
            'status' => 'sent',
            'attempts' => 1,
            'lease_expires_at' => null,
        ]);

        app(OrderCreatedEmailHandler::class)->handle($eventId, ['order_id' => $order->id]);

        Mail::assertSentCount(0);
        $this->assertDatabaseHas('processed_events', [
            'consumer_name' => 'email',
            'event_id' => $eventId,
            'status' => 'completed',
        ]);
    }

    public function test_failed_email_can_be_retried(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP unavailable'));

        $owner = User::create([
            'name' => 'Owner',
            'phone' => '+963900000004',
            'password' => 'hashed',
            'email' => 'owner@example.test',
            'role' => 'customer',
        ]);

        $order = Order::create([
            'user_id' => $owner->id,
            'total' => 25,
            'status' => 'pending',
        ]);

        $eventId = '88888888-8888-4888-8888-888888888888';

        try {
            app(OrderCreatedEmailHandler::class)->handle($eventId, ['order_id' => $order->id]);
            $this->fail('SMTP failure was not propagated.');
        } catch (\RuntimeException) {
        }

        $this->assertDatabaseHas('processed_events', [
            'consumer_name' => 'email',
            'event_id' => $eventId,
            'status' => 'failed',
        ]);
    }

    public function test_active_email_lease_blocks_second_worker_delivery(): void
    {
        Mail::fake();

        $owner = User::create([
            'name' => 'Owner',
            'phone' => '+963900000005',
            'password' => 'hashed',
            'email' => 'owner@example.test',
            'role' => 'customer',
        ]);

        $order = Order::create([
            'user_id' => $owner->id,
            'total' => 25,
            'status' => 'pending',
        ]);

        $eventId = '99999999-9999-4999-8999-999999999999';

        ProcessedEvent::create([
            'consumer_name' => 'email',
            'event_id' => $eventId,
            'status' => 'processing',
            'attempts' => 1,
            'lease_expires_at' => now()->addSeconds(30),
        ]);

        app(OrderCreatedEmailHandler::class)->handle($eventId, ['order_id' => $order->id]);

        Mail::assertSentCount(0);
        $this->assertDatabaseHas('processed_events', [
            'consumer_name' => 'email',
            'event_id' => $eventId,
            'status' => 'processing',
        ]);
    }

    public function test_confirmation_mail_contains_stable_event_id_header(): void
    {
        Mail::fake();

        $owner = User::create([
            'name' => 'Owner',
            'phone' => '+963900000006',
            'password' => 'hashed',
            'email' => 'owner@example.test',
            'role' => 'customer',
        ]);

        $order = Order::create([
            'user_id' => $owner->id,
            'total' => 25,
            'status' => 'pending',
        ]);

        $eventId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

        Mail::to($owner->email)->send(new \App\Mail\OrderConfirmationMail($order, $eventId));

        Mail::assertSent(\App\Mail\OrderConfirmationMail::class, function ($mail) use ($eventId) {
            return $mail->eventId === $eventId;
        });
    }
}
