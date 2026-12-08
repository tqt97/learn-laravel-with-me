<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InsufficientStockException extends Exception
{
    public function __construct(
        public readonly string $productName,
        public readonly int $availableStock,
        public readonly int $requestedQuantity,
    ) {
        $message = "Sản phẩm '{$productName}' không đủ tồn kho (Còn lại: {$availableStock}, Yêu cầu: {$requestedQuantity}).";
        parent::__construct($message);
    }

    /**
     * Laravel sẽ tự động gọi hàm này khi Exception được bắn ra trong HTTP Request
     */
    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'error' => 'INSUFFICIENT_STOCK',
            'details' => [
                'product_name' => $this->productName,
                'available_stock' => $this->availableStock,
                'requested_quantity' => $this->requestedQuantity,
            ],
        ], 422); // 422 Unprocessable Entity: Dữ liệu hợp lệ về định dạng nhưng vi phạm nghiệp vụ
    }
}
