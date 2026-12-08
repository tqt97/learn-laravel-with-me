<?php

namespace App\Console\Commands;

use App\DTOs\UpdateOrderDTO;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('orders:cancel-expired')]
#[Description('Tự động hủy các đơn hàng quá hạn thanh toán và hoàn tồn kho')]
class CancelExpiredOrders extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(OrderService $orderService): int
    {
        $count = 0;

        // Dùng chunkById để xử lý từng lô 100 đơn, tránh tràn RAM khi có nhiều đơn
        Order::query()
            ->where('status', OrderStatus::PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->chunkById(100, function ($orders) use ($orderService, &$count): void {
                foreach ($orders as $order) {
                    $orderService->updateOrder(
                        $order,
                        new UpdateOrderDTO(
                            status: OrderStatus::CANCELLED,
                            cancelReason: 'Hệ thống tự động hủy do quá hạn thanh toán.'
                        )
                    );
                    $count++;
                }
            });

        $this->info("Đã hủy tự động {$count} đơn hàng quá hạn.");

        return self::SUCCESS;
    }
}
