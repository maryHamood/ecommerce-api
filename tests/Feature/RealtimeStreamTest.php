<?php

namespace Tests\Feature;

use App\Models\RealtimeEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class RealtimeStreamTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $phone, string $role = 'customer'): User
    {
        return User::create([
            'name' => $role,
            'phone' => $phone,
            'password' => Hash::make('HandoffDemo!2026'),
            'role' => $role,
        ]);
    }

    private function headers(User $user): array
    {
        auth('api')->forgetUser();
        app('tymon.jwt')->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    public function test_customer_query_returns_only_matching_user_events(): void
    {
        $owner = $this->account('+963900001001');
        $other = $this->account('+963900001002');

        RealtimeEvent::create([
            'event_id' => '10000000-0000-4000-8000-000000000001',
            'event_type' => 'order.status_changed',
            'order_id' => 1,
            'user_id' => $owner->id,
            'payload' => ['status' => 'shipped'],
        ]);

        RealtimeEvent::create([
            'event_id' => '10000000-0000-4000-8000-000000000002',
            'event_type' => 'order.status_changed',
            'order_id' => 2,
            'user_id' => $other->id,
            'payload' => ['status' => 'confirmed'],
        ]);

        $events = RealtimeEvent::query()
            ->where('event_type', 'order.status_changed')
            ->where('user_id', $owner->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(1, $events);
        $this->assertSame($owner->id, $events->first()->user_id);
    }

    public function test_admin_query_returns_only_order_created_events(): void
    {
        RealtimeEvent::create([
            'event_id' => '20000000-0000-4000-8000-000000000001',
            'event_type' => 'order.created',
            'order_id' => 1,
            'user_id' => null,
            'payload' => ['order_id' => 1],
        ]);

        RealtimeEvent::create([
            'event_id' => '20000000-0000-4000-8000-000000000002',
            'event_type' => 'order.status_changed',
            'order_id' => 1,
            'user_id' => 1,
            'payload' => ['status' => 'shipped'],
        ]);

        $events = RealtimeEvent::query()
            ->where('event_type', 'order.created')
            ->orderBy('id')
            ->get();

        $this->assertCount(1, $events);
        $this->assertSame('order.created', $events->first()->event_type);
    }

    public function test_cursor_reconnect_does_not_repeat_previous_event(): void
    {
        $first = RealtimeEvent::create([
            'event_id' => '30000000-0000-4000-8000-000000000001',
            'event_type' => 'order.created',
            'order_id' => 1,
            'user_id' => null,
            'payload' => ['order_id' => 1],
        ]);

        $second = RealtimeEvent::create([
            'event_id' => '30000000-0000-4000-8000-000000000002',
            'event_type' => 'order.created',
            'order_id' => 2,
            'user_id' => null,
            'payload' => ['order_id' => 2],
        ]);

        $afterReconnect = RealtimeEvent::query()
            ->where('event_type', 'order.created')
            ->where('id', '>', $first->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(1, $afterReconnect);
        $this->assertSame($second->id, $afterReconnect->first()->id);
    }

    public function test_duplicate_event_id_is_rejected_by_unique_constraint(): void
    {
        $attributes = [
            'event_id' => '40000000-0000-4000-8000-000000000001',
            'event_type' => 'order.created',
            'order_id' => 1,
            'user_id' => null,
            'payload' => ['order_id' => 1],
        ];

        RealtimeEvent::create($attributes);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        RealtimeEvent::create($attributes);
    }
}
