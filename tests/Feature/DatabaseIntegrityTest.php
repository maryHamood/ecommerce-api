<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DatabaseIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::create([
            'name' => 'Integrity Owner',
            'phone' => '+963900010001',
            'password' => Hash::make('HandoffDemo!2026'),
            'role' => 'customer',
        ]);
    }

    private function product(): Product
    {
        $category = Category::create(['name' => 'Integrity Category']);

        return Product::create([
            'name' => 'Integrity Product',
            'price' => 25.50,
            'category_id' => $category->id,
        ]);
    }

    public function test_foreign_key_rejects_orphan_order(): void
    {
        $this->expectException(QueryException::class);

        Order::create([
            'user_id' => 999999,
            'total' => 25.50,
            'status' => 'pending',
        ]);
    }

    public function test_deleting_user_cascades_to_its_orders_and_order_items(): void
    {
        $owner = $this->owner();
        $product = $this->product();
        $order = Order::create([
            'user_id' => $owner->id,
            'total' => 25.50,
            'status' => 'pending',
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 25.50,
        ]);

        $owner->delete();

        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
        $this->assertDatabaseMissing('order_items', ['id' => $item->id]);
    }

    public function test_unique_product_name_is_enforced(): void
    {
        $this->product();

        $this->expectException(QueryException::class);

        $category = Category::firstOrFail();
        Product::create([
            'name' => 'Integrity Product',
            'price' => 30,
            'category_id' => $category->id,
        ]);
    }

    public function test_transaction_rolls_back_all_database_writes(): void
    {
        try {
            DB::transaction(function () {
                $owner = $this->owner();

                Order::create([
                    'user_id' => $owner->id,
                    'total' => 10,
                    'status' => 'pending',
                ]);

                throw new \RuntimeException('forced rollback');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('forced rollback', $exception->getMessage());
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_duplicate_order_item_is_detected_only_as_application_gap_when_mysql_is_not_used(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite does not exercise MySQL row locks or MySQL-specific decimal constraints.');
        }

        $owner = $this->owner();
        $product = $this->product();
        $order = Order::create([
            'user_id' => $owner->id,
            'total' => 51,
            'status' => 'pending',
        ]);

        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 25.50]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 25.50]);

        $this->assertSame(2, OrderItem::where('order_id', $order->id)->where('product_id', $product->id)->count());
    }

    public function test_mysql_decimal_constraints_require_isolated_mysql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires isolated MySQL test database.');
        }

        $this->expectException(QueryException::class);

        $owner = $this->owner();
        Order::create([
            'user_id' => $owner->id,
            'total' => 99999999.99 + 1,
            'status' => 'pending',
        ]);
    }
}
