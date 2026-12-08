<?php

namespace App\DTOs;

use App\Enums\OrderStatus;
use App\Http\Requests\UpdateOrderRequest;

readonly class UpdateOrderDTO
{
    public function __construct(
        public ?string $shippingAddress = null,
        public ?OrderStatus $status = null,
        public ?string $cancelReason = null,
    ) {}

    public static function fromRequest(UpdateOrderRequest $request): self
    {
        $status = $request->validated('status');

        return new self(
            shippingAddress: $request->validated('shipping_address'),
            status: $status ? OrderStatus::from($status) : null,
            cancelReason: $request->validated('cancel_reason'),
        );
    }
}
