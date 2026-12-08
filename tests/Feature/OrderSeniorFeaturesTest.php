<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Events\OrderCreated;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class OrderSeniorFeaturesTest extends TestCase
{
    use RefreshDatabase;

    public function test_idempotency_key_prevents_duplicate_orders(): void
    {
        Event::fake([OrderCreated::class]);
        $user = User::factory()->create();
        $product = Product::factory()->create(['price' => 100000, 'stock' => 10]);

        $payload = [
            'shipping_address' => '123 Lê Lợi, TP.HCM',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ];

        $headers = ['Idempotency-Key' => 'unique-key-123'];

        // Gửi request lần 1 -> Tạo đơn mới (201)
        $res1 = $this->actingAs($user, 'sanctum')
            ->withHeaders($headers)
            ->postJson('/api/orders', $payload);
        $res1->assertCreated();

        // Gửi request lần 2 với CÙNG Idempotency-Key -> Trả về kết quả cũ, KHÔNG tạo đơn mới
        $res2 = $this->actingAs($user, 'sanctum')
            ->withHeaders($headers)
            ->postJson('/api/orders', $payload);
        $res2->assertCreated()
            ->assertHeader('X-Idempotent-Replayed', 'true');

        // Kiểm tra DB: Chỉ có đúng 1 đơn hàng và tồn kho chỉ bị trừ 2 (còn 8)
        $this->assertDatabaseCount('orders', 1);
        $this->assertEquals(8, $product->fresh()->stock);
    }

    public function test_expired_orders_are_cancelled_and_stock_restored(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['stock' => 5]);

        $order = Order::create([
            'order_code' => 'ORD-TEST-001',
            'user_id' => $user->id,
            'shipping_address' => 'TP.HCM',
            'total_amount' => 100000,
            'status' => OrderStatus::PENDING,
            'expires_at' => now()->subMinutes(5), // Đã quá hạn 5 phút
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 50000,
        ]);

        // Chạy Artisan Command hủy đơn quá hạn
        $this->artisan('orders:cancel-expired')->assertExitCode(0);

        // Kiểm tra: Đơn đã bị hủy, kho tăng từ 5 lên 7, và có log trong order_histories
        $this->assertEquals(OrderStatus::CANCELLED, $order->fresh()->status);
        $this->assertEquals(7, $product->fresh()->stock);
        $this->assertDatabaseHas('order_histories', [
            'order_id' => $order->id,
            'from_status' => 'pending',
            'to_status' => 'cancelled',
            'changed_by' => null,
            'note' => 'Hệ thống tự động hủy do quá hạn thanh toán.',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'cancel_reason' => 'Hệ thống tự động hủy do quá hạn thanh toán.',
        ]);
    }
}
