<?php

namespace App\Listeners;

use App\Events\OrderCreated;
use App\Mail\OrderConfirmationMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendOrderConfirmationEmail implements ShouldQueue
{
    use InteractsWithQueue;

    // Tự động thử lại tối đa 3 lần nếu gửi mail bị lỗi mạng
    public int $tries = 3;

    public function handle(OrderCreated $event): void
    {
        $order = $event->order->loadMissing(['user', 'items.product']);

        Mail::to($order->user->email)->send(new OrderConfirmationMail($order));

        Log::info("Đã gửi email xác nhận cho đơn hàng #{$order->id} (User ID: {$order->user_id}).");
    }
}
