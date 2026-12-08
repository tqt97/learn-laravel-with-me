<?php

namespace App\Services;

use App\DTOs\CreateOrderDTO;
use App\DTOs\UpdateOrderDTO;
use App\Enums\OrderStatus;
use App\Events\OrderCreated;
use App\Events\OrderStatusChanged;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Models\Order;
use App\Models\Product;
use App\Pipelines\Pricing\ApplyVoucherPipe;
use App\Pipelines\Pricing\CalculateShippingPipe;
use App\Pipelines\Pricing\CalculateTaxAndTotalPipe;
use App\Pipelines\Pricing\OrderPricingContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Pipeline;
use Illuminate\Support\Str;

class OrderService
{
    /**
     * Lấy danh sách đơn hàng có phân trang & lọc theo trạng thái
     */
    public function getOrders(int $userId, ?string $status = null, int $perPage = 15): LengthAwarePaginator
    {
        return Order::query()
            ->where('user_id', $userId) // Chỉ lấy đơn của chính user này
            ->with('items.product')
            ->when($status, fn ($query) => $query->where('status', $status))
            ->latest('created_at')
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * @throws InsufficientStockException
     */
    public function createOrder(CreateOrderDTO $dto): Order
    {
        // Toàn bộ quá trình khóa dòng, kiểm tra, trừ kho và tạo đơn nằm gọn trong 1 Transaction
        return DB::transaction(function () use ($dto) {
            // 1. Lấy danh sách product_id và SẮP XẾP tăng dần để tránh Deadlock khi khóa nhiều dòng
            $productIds = array_column($dto->items, 'product_id');
            sort($productIds);

            // 2. Truy vấn kèm lockForUpdate(): Khóa các dòng sản phẩm này lại cho đến khi Transaction kết thúc
            $products = Product::query()
                ->whereIn('id', $productIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $subtotal = 0;
            $orderItemsData = [];

            // 3. Kiểm tra tồn kho, trừ kho và tính tổng tiền hàng gốc
            foreach ($dto->items as $item) {
                $product = $products->get((int) $item['product_id']);
                $quantity = $item['quantity'];

                if ($product === null) {
                    throw (new ModelNotFoundException)->setModel(Product::class, [(int) $item['product_id']]);
                }

                if ($product->stock < $quantity) {
                    throw new InsufficientStockException(
                        productName: $product->name,
                        availableStock: $product->stock,
                        requestedQuantity: $quantity
                    );
                }

                $product->decrement('stock', $quantity);

                $subtotal += $this->toMinorUnits((string) $product->price) * $quantity;

                $orderItemsData[] = [
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'price' => $product->price,
                ];
            }

            // 4. Chạy Pricing Pipeline để tính Voucher, Phí ship và Thuế VAT
            $pricing = Pipeline::send(new OrderPricingContext(
                subtotal: $subtotal,
                voucherCode: $dto->voucherCode
            ))
                ->through([
                    ApplyVoucherPipe::class,
                    CalculateShippingPipe::class,
                    CalculateTaxAndTotalPipe::class,
                ])
                ->thenReturn();

            // 5. Tạo đơn hàng chính với tổng tiền cuối cùng ($pricing->grandTotal)
            $order = Order::create([
                'user_id' => $dto->userId,
                'shipping_address' => $dto->shippingAddress,
                'subtotal' => OrderPricingContext::formatMinorUnits($pricing->subtotal),
                'discount_amount' => OrderPricingContext::formatMinorUnits($pricing->discount),
                'shipping_fee' => OrderPricingContext::formatMinorUnits($pricing->shippingFee),
                'tax_amount' => OrderPricingContext::formatMinorUnits($pricing->tax),
                'total_amount' => OrderPricingContext::formatMinorUnits($pricing->grandTotal),
                'status' => OrderStatus::PENDING,
                'order_code' => 'ORD-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                'expires_at' => now()->addMinutes(15),
            ]);

            // 6. Tạo chi tiết đơn hàng
            $order->items()->createMany($orderItemsData);

            // 7. Bắn sự kiện created sau khi DB đã commit thành công
            DB::afterCommit(fn () => OrderCreated::dispatch($order));

            // 8. Eager load sẵn relationship để OrderResource dùng mà không gây N+1 Query
            return $order->load('items.product');
        });
    }

    /**
     * Lấy chi tiết 1 đơn hàng
     */
    public function getOrderDetail(Order $order): Order
    {
        return $order->load('items.product');
    }

    /**
     * Cập nhật đơn hàng (Tự động hoàn kho nếu hủy đơn)
     */
    public function updateOrder(Order $order, UpdateOrderDTO $dto): Order
    {
        return DB::transaction(function () use ($order, $dto) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $oldStatus = $order->status;

            if ($dto->shippingAddress !== null && $oldStatus !== OrderStatus::PENDING) {
                throw new \DomainException('Chỉ có thể thay đổi địa chỉ giao hàng khi đơn hàng đang chờ xử lý.');
            }

            // Kiểm tra State Machine nếu có yêu cầu đổi trạng thái
            if ($dto->status && ! $oldStatus->canTransitionTo($dto->status)) {
                throw new InvalidOrderStatusTransitionException($oldStatus, $dto->status);
            }

            $dataToUpdate = array_filter([
                'shipping_address' => $dto->shippingAddress,
                'status' => $dto->status,
                'cancel_reason' => $dto->cancelReason,
            ], fn ($value) => ! is_null($value));

            $order->update($dataToUpdate);

            // Hoàn kho nếu chuyển sang CANCELLED hoặc RETURNED
            $shouldRestoreStock = in_array($dto->status, [OrderStatus::CANCELLED, OrderStatus::RETURNED])
                && ! in_array($oldStatus, [OrderStatus::CANCELLED, OrderStatus::RETURNED]);

            if ($shouldRestoreStock) {
                $this->restoreStock($order);
            }

            // Bắn Event gửi email thông báo nếu trạng thái thực sự thay đổi
            if ($dto->status && $oldStatus !== $dto->status) {
                $changedBy = Auth::id();
                DB::afterCommit(fn () => OrderStatusChanged::dispatch($order, $oldStatus, $dto->status, $changedBy));
            }

            return $order->load('items.product');
        });
    }

    /**
     * Xóa đơn hàng (Hoàn kho nếu đơn vẫn đang chờ xử lý)
     */
    public function deleteOrder(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($order->status === OrderStatus::PENDING) {
                $this->restoreStock($order);
            }

            $order->delete();
        });
    }

    /**
     * Hàm nội bộ: Hoàn lại số lượng sản phẩm vào kho
     */
    private function restoreStock(Order $order): void
    {
        $order->loadMissing('items');
        $quantities = $order->items->groupBy('product_id')->map(
            fn ($items): int => (int) $items->sum('quantity')
        );
        $productIds = $quantities->keys()->sort()->values();
        $products = Product::query()
            ->whereIn('id', $productIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($productIds as $productId) {
            $quantity = (int) $quantities->get($productId, 0);
            $products->get((int) $productId)?->increment('stock', $quantity);
        }
    }

    private function toMinorUnits(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0');

        return ((int) $whole * 100) + (int) $fraction;
    }
}
