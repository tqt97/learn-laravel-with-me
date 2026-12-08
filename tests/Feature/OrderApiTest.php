<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Events\OrderCreated;
use App\Listeners\SendOrderConfirmationEmail;
use App\Mail\OrderConfirmationMail;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

test('returns 401 when a token is not provided to create another token', function () {
    $this->postJson('/api/tokens/create', [
        'token_name' => 'secondary',
    ])->assertUnauthorized();
});

test('returns 401 when a token is not provided to create an order', function () {
    $product = Product::factory()->create();

    $this->postJson('/api/orders', [
        'shipping_address' => '123 Nguyen Hue, TP.HCM',
        'items' => [['product_id' => $product->id, 'quantity' => 1]],
    ])->assertUnauthorized();
});

test('returns validation errors for an invalid order payload', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['shipping_address', 'items']);
});

test('rejects duplicate products and quantities above the per-item limit', function () {
    $user = User::factory()->create();
    $product = Product::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [
            'shipping_address' => '123 Nguyen Hue, TP.HCM',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items.1.product_id']);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [
            'shipping_address' => '123 Nguyen Hue, TP.HCM',
            'items' => [['product_id' => $product->id, 'quantity' => 101]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items.0.quantity']);
});

test('logs in with credentials and can use the returned Sanctum token', function () {
    $user = User::factory()->create([
        'password' => Hash::make('password'),
    ]);

    $loginResponse = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'password',
        'token_name' => 'orders-client',
    ]);

    $loginResponse->assertOk()
        ->assertJsonPath('token_type', 'Bearer');

    $this->withToken($loginResponse->json('token'))
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('id', $user->id);
});

test('returns 401 for invalid login credentials', function () {
    $user = User::factory()->create();

    $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
        'token_name' => 'local-testing',
    ])->assertUnauthorized();
});

test('rate limits repeated login attempts by email and IP', function () {
    $user = User::factory()->create();
    $payload = [
        'email' => $user->email,
        'password' => 'wrong-password',
        'token_name' => 'local-testing',
    ];

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('/api/login', $payload)->assertUnauthorized();
    }

    $this->postJson('/api/login', $payload)->assertTooManyRequests();
});

test('creates a secondary token for an authenticated user', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/tokens/create', ['token_name' => 'secondary'])
        ->assertOk()
        ->assertJsonStructure(['token']);
});

test('rejects the same idempotency key for a different payload', function () {
    Event::fake([OrderCreated::class]);
    $user = User::factory()->create();
    $product = Product::factory()->create(['price' => 100000, 'stock' => 10]);

    $payload = [
        'shipping_address' => '123 Lê Lợi, TP.HCM',
        'items' => [['product_id' => $product->id, 'quantity' => 2]],
    ];

    $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'same-key')
        ->postJson('/api/orders', $payload)
        ->assertCreated();

    $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'same-key')
        ->postJson('/api/orders', [...$payload, 'shipping_address' => 'Địa chỉ khác'])
        ->assertConflict();

    expect(Order::count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(8);
});

test('replays an idempotent order from persistent storage after the cache is cleared', function () {
    Event::fake([OrderCreated::class]);
    $user = User::factory()->create();
    $product = Product::factory()->create(['stock' => 5]);
    $payload = [
        'shipping_address' => '123 Nguyen Hue, TP.HCM',
        'items' => [['product_id' => $product->id, 'quantity' => 1]],
    ];

    $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'persistent-key')
        ->postJson('/api/orders', $payload)
        ->assertCreated();

    cache()->flush();

    $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'persistent-key')
        ->postJson('/api/orders', $payload)
        ->assertCreated()
        ->assertHeader('X-Idempotent-Replayed', 'true');

    expect(Order::count())->toBe(1)
        ->and(IdempotencyKey::count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(4);
});

test('allows a valid retry after an idempotent request fails validation', function () {
    Event::fake([OrderCreated::class]);
    $user = User::factory()->create();
    $product = Product::factory()->create(['stock' => 5]);

    $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'validation-retry')
        ->postJson('/api/orders', [])
        ->assertUnprocessable();

    $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'validation-retry')
        ->postJson('/api/orders', [
            'shipping_address' => '123 Nguyen Hue, TP.HCM',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])
        ->assertCreated();

    expect(Order::count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(4);
});

test('rejects an order that exceeds the locked product stock without side effects', function () {
    Event::fake([OrderCreated::class]);
    $user = User::factory()->create();
    $product = Product::factory()->create(['stock' => 1]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [
            'shipping_address' => '123 Nguyen Hue, TP.HCM',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error', 'INSUFFICIENT_STOCK');

    expect(Order::count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(1);
});

test('calculates voucher shipping tax and total amounts in the order response', function () {
    Event::fake([OrderCreated::class]);
    $user = User::factory()->create();
    $product = Product::factory()->create(['price' => 999.99, 'stock' => 5]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'shipping_address' => '123 Nguyen Hue, TP.HCM',
        'voucher_code' => 'SALE10',
        'items' => [['product_id' => $product->id, 'quantity' => 3]],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.subtotal', '2999.97')
        ->assertJsonPath('data.discount_amount', '300.00')
        ->assertJsonPath('data.shipping_fee', '30000.00')
        ->assertJsonPath('data.tax_amount', '216.00')
        ->assertJsonPath('data.total_amount', '32915.97');

    Event::assertDispatched(OrderCreated::class);
});

test('queues and sends the order confirmation mail after creating an order', function () {
    Mail::fake();
    $user = User::factory()->create();
    $product = Product::factory()->create(['stock' => 5]);

    $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'shipping_address' => '123 Nguyen Hue, TP.HCM',
        'items' => [['product_id' => $product->id, 'quantity' => 1]],
    ])->assertCreated();

    Mail::assertSent(OrderConfirmationMail::class);
});

test('queues the confirmation listener when the queue is asynchronous', function () {
    Queue::fake();
    $user = User::factory()->create();
    $product = Product::factory()->create(['stock' => 5]);

    $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'shipping_address' => '123 Nguyen Hue, TP.HCM',
        'items' => [['product_id' => $product->id, 'quantity' => 1]],
    ])->assertCreated();

    Queue::assertPushed(CallQueuedListener::class, function (CallQueuedListener $job): bool {
        return $job->class === SendOrderConfirmationEmail::class;
    });
});

test('returns 422 and preserves stock for an invalid status transition', function () {
    Event::fake([OrderCreated::class]);
    $user = User::factory()->create();
    $product = Product::factory()->create(['stock' => 5]);

    $orderId = $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [
            'shipping_address' => '123 Nguyen Hue, TP.HCM',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])
        ->json('data.id');

    $order = Order::findOrFail($orderId);

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/orders/{$order->order_code}", ['status' => OrderStatus::SHIPPED->value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);

    expect($product->fresh()->stock)->toBe(4)
        ->and(Order::find($orderId)->status)->toBe(OrderStatus::PENDING);
});

test('returns 429 after the create-order limit is reached', function () {
    Event::fake([OrderCreated::class]);
    $user = User::factory()->create();
    $product = Product::factory()->create(['stock' => 20]);

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', [
                'shipping_address' => '123 Nguyen Hue, TP.HCM',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertCreated();
    }

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [
            'shipping_address' => '123 Nguyen Hue, TP.HCM',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])
        ->assertTooManyRequests();
});

test('returns 403 when a non-owner reads another users order', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $order = Order::factory()->for($owner)->create();

    $this->actingAs($otherUser, 'sanctum')
        ->getJson("/api/orders/{$order->order_code}")
        ->assertForbidden();
});

test('lists and shows orders owned by the authenticated user', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders')
        ->assertOk()
        ->assertJsonPath('data.0.id', $order->id);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$order->order_code}")
        ->assertOk()
        ->assertJsonPath('data.id', $order->id);
});

test('returns 403 when a non-owner updates or deletes an order', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $order = Order::factory()->for($owner)->create();

    $this->actingAs($otherUser, 'sanctum')
        ->patchJson("/api/orders/{$order->order_code}", ['shipping_address' => 'Unauthorized'])
        ->assertForbidden();

    $this->actingAs($otherUser, 'sanctum')
        ->deleteJson("/api/orders/{$order->order_code}")
        ->assertForbidden();
});

test('prevents public users from changing payment status', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/orders/{$order->order_code}", ['status' => OrderStatus::PAID->value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);
});

test('requires a reason when cancelling or returning an order', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/orders/{$order->order_code}", ['status' => OrderStatus::CANCELLED->value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cancel_reason']);
});

test('prevents changing the shipping address after an order leaves pending', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create(['status' => OrderStatus::PAID]);

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/orders/{$order->order_code}", ['shipping_address' => 'New address'])
        ->assertUnprocessable()
        ->assertJsonPath('error', 'ORDER_UPDATE_NOT_ALLOWED');
});

test('prevents deleting an order after payment', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create(['status' => OrderStatus::PAID]);

    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/orders/{$order->order_code}")
        ->assertForbidden();

    $this->assertNotSoftDeleted($order);
});

test('soft deletes an order owned by the authenticated user', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();

    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/orders/{$order->order_code}")
        ->assertNoContent();

    $this->assertSoftDeleted($order);
});

test('returns the stock when a shipped order is returned', function () {
    Event::fake([OrderCreated::class]);
    $user = User::factory()->create();
    $product = Product::factory()->create(['stock' => 5]);

    $orderId = $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [
            'shipping_address' => '123 Nguyen Hue, TP.HCM',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])
        ->json('data.id');

    $order = Order::findOrFail($orderId);
    $order->update(['status' => OrderStatus::SHIPPED]);

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/orders/{$order->order_code}", [
            'status' => OrderStatus::RETURNED->value,
            'cancel_reason' => 'Sản phẩm bị lỗi',
        ])
        ->assertOk();

    expect($product->fresh()->stock)->toBe(5)
        ->and(Order::find($orderId)->status)->toBe(OrderStatus::RETURNED);

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/orders/{$order->order_code}", ['status' => OrderStatus::CANCELLED->value])
        ->assertUnprocessable();
});

test('rejects an invalid order status filter', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders?status=unknown')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);
});

test('rejects a per-page value above the API limit', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders?per_page=101')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);
});

test('cancelling an order restores stock and records the authenticated actor', function () {
    Event::fake([OrderCreated::class]);
    $user = User::factory()->create();
    $product = Product::factory()->create(['price' => 100000, 'stock' => 10]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'shipping_address' => '123 Lê Lợi, TP.HCM',
        'items' => [['product_id' => $product->id, 'quantity' => 2]],
    ]);

    $orderId = $response->json('data.id');
    $order = Order::findOrFail($orderId);

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/orders/{$order->order_code}", [
            'status' => OrderStatus::CANCELLED->value,
            'cancel_reason' => 'Khách yêu cầu hủy',
        ])
        ->assertOk();

    $this->assertDatabaseHas('orders', [
        'id' => $orderId,
        'status' => OrderStatus::CANCELLED->value,
        'cancel_reason' => 'Khách yêu cầu hủy',
    ]);
    $this->assertDatabaseHas('order_histories', [
        'order_id' => $orderId,
        'changed_by' => $user->id,
        'from_status' => OrderStatus::PENDING->value,
        'to_status' => OrderStatus::CANCELLED->value,
        'note' => 'Khách yêu cầu hủy',
    ]);
    expect($product->fresh()->stock)->toBe(10);
});

test('returns orders in a stable order across pagination', function () {
    $user = User::factory()->create();
    $createdAt = now()->startOfSecond();
    $first = Order::factory()->for($user)->create([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);
    $second = Order::factory()->for($user)->create([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders?per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('data.0.id', $second->id);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders?per_page=1&page=2')
        ->assertOk()
        ->assertJsonPath('data.0.id', $first->id);
});
