<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
    <h2>Cảm ơn bạn đã đặt hàng!</h2>
    <p>Đơn hàng <strong>#{{ $order->order_code }}</strong> của bạn đã được tiếp nhận.</p>
    <p><strong>Địa chỉ giao hàng:</strong> {{ $order->shipping_address }}</p>

    <h3>Chi tiết đơn hàng:</h3>
    <ul>
        @foreach ($order->items as $item)
            <li>
                {{ $item->product->name }} — SL: {{ $item->quantity }} × {{ number_format($item->price) }}đ
            </li>
        @endforeach
    </ul>

    <p><strong>Tổng cộng: {{ number_format($order->total_amount) }}đ</strong></p>
</body>
</html>
