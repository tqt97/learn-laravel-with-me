<?php

namespace App\Pipelines\Pricing;

use Closure;

class CalculateShippingPipe
{
    public function handle(OrderPricingContext $context, Closure $next): OrderPricingContext
    {
        // Miễn phí ship cho đơn từ 500,000đ, ngược lại tính 30,000đ
        $context->shippingFee = $context->subtotal >= 50000000 ? 0 : 3000000;

        return $next($context);
    }
}
