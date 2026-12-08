<?php

namespace App\Listeners;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Mail\OrderStatusUpdatedMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;

class SendOrderStatusNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;

    public function handle(OrderStatusChanged $event): void
    {
        // Chỉ gửi email ở các trạng thái quan trọng với khách hàng
        $notifiableStatuses = [
            OrderStatus::SHIPPED,
            OrderStatus::CANCELLED,
            OrderStatus::RETURNED,
        ];

        if (! in_array($event->newStatus, $notifiableStatuses)) {
            return;
        }

        $order = $event->order->loadMissing('user');
        Mail::to($order->user->email)->send(
            new OrderStatusUpdatedMail($order, $event->newStatus)
        );
    }
}
