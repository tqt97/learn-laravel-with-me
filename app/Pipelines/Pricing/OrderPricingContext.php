<?php

namespace App\Pipelines\Pricing;

class OrderPricingContext
{
    public function __construct(
        public int $subtotal,
        public ?string $voucherCode = null,
        public int $discount = 0,
        public int $shippingFee = 0,
        public int $tax = 0,
        public int $grandTotal = 0,
    ) {}

    public static function formatMinorUnits(int $amount): string
    {
        $absoluteAmount = abs($amount);
        $formatted = intdiv($absoluteAmount, 100).'.'.str_pad((string) ($absoluteAmount % 100), 2, '0', STR_PAD_LEFT);

        return $amount < 0 ? '-'.$formatted : $formatted;
    }
}
