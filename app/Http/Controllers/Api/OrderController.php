<?php

namespace App\Http\Controllers\Api;

use App\DTOs\CreateOrderDTO;
use App\DTOs\UpdateOrderDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\IndexOrderRequest;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Requests\UpdateOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orderService
    ) {}

    // GET /api/orders?status=pending&per_page=10
    public function index(IndexOrderRequest $request): AnonymousResourceCollection
    {
        $orders = $this->orderService->getOrders(
            userId: $request->user()->id,
            status: $request->query('status'),
            perPage: min(max((int) $request->query('per_page', 15), 1), 100)
        );

        // OrderResource::collection tự động giữ nguyên cấu trúc phân trang (data, links, meta)
        return OrderResource::collection($orders);
    }

    // POST /api/orders
    public function store(StoreOrderRequest $request): JsonResponse
    {
        $dto = CreateOrderDTO::fromRequest($request);
        $order = $this->orderService->createOrder($dto);

        return (new OrderResource($order))
            ->response()
            ->setStatusCode(201);
    }

    // GET /api/orders/{order}
    public function show(Order $order): OrderResource
    {
        Gate::authorize('view', $order); // Tự động trả về 403 Forbidden nếu không phải chủ đơn
        $order = $this->orderService->getOrderDetail($order);

        return new OrderResource($order);
    }

    // PUT/PATCH /api/orders/{order}
    public function update(UpdateOrderRequest $request, Order $order): OrderResource
    {
        Gate::authorize('update', $order);
        $dto = UpdateOrderDTO::fromRequest($request);
        $updatedOrder = $this->orderService->updateOrder($order, $dto);

        return new OrderResource($updatedOrder);
    }

    // DELETE /api/orders/{order}
    public function destroy(Order $order): JsonResponse
    {
        Gate::authorize('delete', $order);
        $this->orderService->deleteOrder($order);

        return response()->json(null, 204); // 204 No Content: Xóa thành công
    }
}
