<?php

namespace App\Enums;

enum OrderStatus: string
{
    case PENDING = 'pending';
    case PAID = 'paid';
    case SHIPPED = 'shipped';
    case CANCELLED = 'cancelled';
    case RETURNED = 'returned';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Chờ xử lý',
            self::PAID => 'Đã thanh toán',
            self::SHIPPED => 'Đang giao hàng',
            self::CANCELLED => 'Đã hủy',
            self::RETURNED => 'Đã trả hàng',
        };
    }

    /**
     * Kiểm tra xem trạng thái hiện tại có được phép chuyển sang trạng thái mới không
     */
    public function canTransitionTo(self $newStatus): bool
    {
        if ($this === $newStatus) {
            return true;
        }

        return match ($this) {
            self::PENDING => in_array($newStatus, [self::PAID, self::CANCELLED], true),
            self::PAID => in_array($newStatus, [self::SHIPPED, self::CANCELLED], true),
            self::SHIPPED => $newStatus === self::RETURNED, // Đã giao chỉ được chuyển sang Trả hàng
            self::CANCELLED => false,
            self::RETURNED => false,
        };
    }
}
