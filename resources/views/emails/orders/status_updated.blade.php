<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
    <h2>Thông báo cập nhật đơn hàng #{{ $order->order_code }}</h2>
    <p>Trạng thái đơn hàng của bạn vừa được chuyển sang: <strong>{{ $newStatus->label() }}</strong>.</p>

    @if ($order->cancel_reason)
        <p><strong>Lý do:</strong> {{ $order->cancel_reason }}</p>
    @endif

    <p>Cảm ơn bạn đã sử dụng dịch vụ của chúng tôi.</p>
</body>
</html>
