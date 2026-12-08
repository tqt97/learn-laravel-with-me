<?php

namespace App\Pipelines\Pricing;

use Closure;

class CalculateTaxAndTotalPipe
{
    public function handle(OrderPricingContext $context, Closure $next): OrderPricingContext
    {
        $taxableAmount = max(0, $context->subtotal - $context->discount);
        $context->tax = intdiv($taxableAmount * 8 + 50, 100); // Thuế VAT 8%
        $context->grandTotal = $taxableAmount + $context->tax + $context->shippingFee;

        return $next($context);
    }
}
