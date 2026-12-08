<?php

namespace App\Listeners;

use App\Events\OrderStatusChanged;
use App\Models\OrderHistory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class LogOrderStatusHistory implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;

    public function handle(OrderStatusChanged $event): void
    {
        OrderHistory::create([
            'order_id' => $event->order->id,
            'changed_by' => $event->changedBy,
            'from_status' => $event->oldStatus->value,
            'to_status' => $event->newStatus->value,
            'note' => $event->order->cancel_reason,
            'created_at' => now(),
        ]);
    }
}
