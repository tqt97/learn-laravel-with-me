<?php

namespace App\DTOs;

use App\Http\Requests\StoreOrderRequest;

readonly class CreateOrderDTO
{
    public function __construct(
        public int $userId,
        public string $shippingAddress,
        /** @var array<int, array{product_id: int, quantity: int}> */
        public array $items,
        public ?string $voucherCode = null,
    ) {}

    public static function fromRequest(StoreOrderRequest $request): self
    {
        return new self(
            userId: (int) $request->user()->getAuthIdentifier(),
            shippingAddress: $request->validated('shipping_address'),
            items: $request->validated('items'),
            voucherCode: $request->validated('voucher_code'),
        );
    }
}
