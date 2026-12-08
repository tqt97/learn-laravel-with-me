<?php

namespace App\Pipelines\Pricing;

use Closure;

class ApplyVoucherPipe
{
    public function handle(OrderPricingContext $context, Closure $next): OrderPricingContext
    {
        // Ví dụ: Mã SALE10 giảm 10% (Thực tế bạn sẽ truy vấn bảng vouchers)
        if ($context->voucherCode === 'SALE10') {
            $context->discount = intdiv($context->subtotal + 5, 10);
        }

        return $next($context);
    }
}
