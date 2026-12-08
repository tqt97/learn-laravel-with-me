# Consolidated Order API Review Checklist

Tài liệu này tổng hợp 9 điểm yếu thực tế (bảo mật, tranh chấp dữ liệu, nghiệp vụ biên) đã được phát hiện và vá trong quá trình rà soát module **Order API** chuẩn Senior.

> **Kết quả đối chiếu với code hiện tại:** cả 9 mục đã được xử lý ở source và có feature test cho các nhánh quan trọng. Các mục liên quan đến concurrency vẫn cần kiểm chứng thêm bằng integration/load test trên cùng database engine production.

---

## Bảng Tổng Hợp Nhanh (Overview)

| # | Nhóm vấn đề | Mức độ | Mô tả lỗ hổng | File cần sửa |
| :--- | :--- | :--- | :--- | :--- |
| **1** | Bảo mật (Authorization) | 🔴 Nghiêm trọng | User thường có thể tự gửi `status: paid` để xác nhận thanh toán miễn phí. | `UpdateOrderRequest.php` |
| **2** | Race Condition | 🔴 Nghiêm trọng | Khách bấm hủy đơn trùng lúc Cronjob hủy đơn $\rightarrow$ hoàn kho 2 lần. | `OrderService.php` (`updateOrder`) |
| **3** | Validation / Edge Case | 🟠 Cao | Khách gửi 2 dòng trùng `product_id` trong cùng mảng `items`. | `StoreOrderRequest.php` |
| **4** | Bảo mật (DoS) | 🟠 Cao | Hacker gửi `?per_page=1000000` gây tràn RAM sập server. | `OrderController.php` (`index`) |
| **5** | Nghiệp vụ (Thiếu dữ liệu) | 🟡 Trung bình | Chưa nhận và bắt buộc `cancel_reason` khi Hủy / Trả hàng từ API. | `UpdateOrderRequest.php`, `UpdateOrderDTO.php`, `OrderService.php` |
| **6** | Nghiệp vụ & Race Condition | 🔴 Nghiêm trọng | User xóa được đơn đã `PAID`/`SHIPPED`; `deleteOrder()` chưa khóa dòng dễ hoàn kho 2 lần. | `OrderPolicy.php`, `OrderService.php` (`deleteOrder`) |
| **7** | Nghiệp vụ (Edge Case) | 🟡 Trung bình | Cho phép đổi `shipping_address` ngay cả khi đơn đã `SHIPPED` hoặc `CANCELLED`. | `OrderService.php` (`updateOrder`) |
| **8** | Database (Deadlock) | 🟠 Cao | `restoreStock()` cập nhật tồn kho không theo thứ tự `product_id` $\rightarrow$ dễ gây Deadlock. | `OrderService.php` (`restoreStock`) |
| **9** | Bảo mật (ID Enumeration) | 🟡 Trung bình | URL dùng ID tự tăng (`/api/orders/1`) làm lộ tổng doanh số hệ thống. | `Order.php` (`getRouteKeyName`) |

---

## Chi Tiết 9 Lỗ Hổng & Cách Khắc Phục

### 1. Chặn User tự xác nhận thanh toán (`PAID` / `SHIPPED`)
* **Vấn đề:** `UpdateOrderRequest` cho phép mọi giá trị trong `OrderStatus` Enum, khiến user thường có thể gửi `PATCH /api/orders/{code}` với `{"status": "paid"}`.
* **Giải pháp hiện tại:** Public Order API chỉ cho phép user gửi `cancelled` hoặc `returned`. `paid`/`shipped` phải đến từ payment/fulfillment flow riêng; project hiện chưa có `is_admin`, nên không đưa nhánh admin giả định vào request:
```php
$allowedStatuses = [
    OrderStatus::CANCELLED->value,
    OrderStatus::RETURNED->value,
];

'status' => ['sometimes', 'required', Rule::in($allowedStatuses)],
```

### 2. Chống Race Condition hoàn kho 2 lần trong `updateOrder()`
* **Vấn đề:** User bấm hủy đơn cùng thời điểm Cronjob `CancelExpiredOrders` chạy $\rightarrow$ cả 2 cùng thấy trạng thái `PENDING` và cộng lại tồn kho 2 lần.
* **Giải pháp:** Khóa dòng `Order` bằng `lockForUpdate()` ngay đầu `DB::transaction()` trong `OrderService::updateOrder()`:
```php
$lockedOrder = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();
$oldStatus = $lockedOrder->status;
```

### 3. Chặn gửi trùng `product_id` trong giỏ hàng
* **Vấn đề:** Request tạo đơn có 2 phần tử trong `items` chứa cùng một `product_id`.
* **Giải pháp:** Thêm rule `distinct` và giới hạn số lượng hợp lý trong `app/Http/Requests/StoreOrderRequest.php`:
```php
'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
'items.*.quantity'   => ['required', 'integer', 'min:1', 'max:100'],
```

### 4. Chống tấn công DoS qua tham số phân trang (`per_page`)
* **Vấn đề:** Truyền `?per_page=1000000` ép Database load toàn bộ bảng vào RAM.
* **Giải pháp:** `IndexOrderRequest` validate `per_page` trong khoảng `[1, 100]` trước khi Controller gọi query; Controller vẫn clamp defensively:
```php
'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
```
Input `per_page=101` hoặc `per_page=1000000` trả `422`, không chạy query phân trang quá lớn.

### 5. Bổ sung & bắt buộc `cancel_reason` khi Hủy / Trả hàng
* **Vấn đề:** Database và Email đã có cột `cancel_reason` nhưng API chưa nhận trường này.
* **Giải pháp:**
  * Thêm rule vào `UpdateOrderRequest`: `'cancel_reason' => ['required_if:status,cancelled,returned', 'nullable', 'string', 'max:255']` để khớp với cột `orders.cancel_reason` hiện là `VARCHAR(255)`.
  * Bổ sung thuộc tính `public ?string $cancelReason = null` vào `UpdateOrderDTO` và truyền vào `OrderService::updateOrder()`.

### 6. Chặn xóa đơn đã thanh toán & khóa dòng khi xóa
* **Vấn đề:** User có thể xóa đơn đã `PAID`/`SHIPPED`, và `deleteOrder()` chưa khóa dòng nên dễ bị hoàn kho trùng.
* **Giải pháp:**
  * Trong `OrderPolicy::delete()`: Chỉ cho xóa khi trạng thái là `PENDING` hoặc `CANCELLED`:
    ```php
    return $user->id === $order->user_id
        && in_array($order->status, [OrderStatus::PENDING, OrderStatus::CANCELLED]);
    ```
  * Trong `OrderService::deleteOrder()`: Dùng `Order::where('id', $order->id)->lockForUpdate()->firstOrFail()` trước khi kiểm tra và hoàn kho.

### 7. Chặn sửa địa chỉ giao hàng khi đơn đã xử lý
* **Vấn đề:** User gửi `PATCH` chỉ chứa `shipping_address` vẫn sửa được địa chỉ của đơn đã `SHIPPED` hoặc `CANCELLED`.
* **Giải pháp:** Kiểm tra điều kiện trong `OrderService::updateOrder()` và cấu hình render `\DomainException` trả về HTTP `422` trong `bootstrap/app.php`:
```php
if (!is_null($dto->shippingAddress) && $oldStatus !== OrderStatus::PENDING) {
    throw new \DomainException('Chỉ có thể thay đổi địa chỉ giao hàng khi đơn hàng đang chờ xử lý.');
}
```

### 8. Chống Deadlock khi hoàn tồn kho (`restoreStock`)
* **Vấn đề:** `createOrder()` khóa sản phẩm theo `product_id` tăng dần, nhưng `restoreStock()` lại duyệt vòng lặp không sắp xếp $\rightarrow$ nguy cơ Deadlock khi nhiều giao dịch chạy song song.
* **Giải pháp:** Tổng hợp quantity theo product, lấy danh sách ID tăng dần để lock, sau đó cũng increment theo chính danh sách đã sort trong `OrderService::restoreStock()`:
```php
$productIds = $quantities->keys()->sort()->values();
$products = Product::whereIn('id', $productIds)->lockForUpdate()->get()->keyBy('id');

foreach ($productIds as $productId) {
    $products->get($productId)?->increment('stock', $quantities->get($productId, 0));
}
```

### 9. Chống lộ doanh số qua URL (ID Enumeration)
* **Vấn đề:** URL `/api/orders/1`, `/api/orders/2` để lộ tổng số đơn hàng của hệ thống.
* **Giải pháp:** Đổi Route Model Binding sang cột `order_code` trong `app/Models/Order.php` để URL thành `/api/orders/ORD-20261208-A1B2C3`:
```php
public function getRouteKeyName(): string
{
    return 'order_code';
}
```

---

## Checklist Kiểm Thử Nhanh Trước Khi Chuyển Giai Đoạn

- [x] Gửi `POST /api/orders` có 2 item trùng `product_id` $\rightarrow$ Trả về `422`.
- [x] User thường gửi `PATCH /api/orders/{order_code}` với `status: paid` $\rightarrow$ Trả về `422`.
- [x] Gửi `PATCH /api/orders/{order_code}` với `status: cancelled` thiếu `cancel_reason` $\rightarrow$ Trả về `422`.
- [x] Gửi `GET /api/orders?per_page=99999` $\rightarrow$ Bị từ chối `422`; input hợp lệ tối đa `100`.
- [x] Gửi `GET /api/orders?per_page=101` $\rightarrow$ Bị từ chối `422` trước khi query database.
- [x] Gửi `DELETE /api/orders/{order_code}` cho đơn `PAID` $\rightarrow$ Trả về `403 Forbidden`.
- [x] Gửi `PATCH /api/orders/{order_code}` đổi `shipping_address` cho đơn `SHIPPED` $\rightarrow$ Trả về `422`.
- [x] Chạy `php artisan test` $\rightarrow$ Feature Tests **PASS**.

### Những giới hạn chưa được checklist này chứng minh

- Chưa có load test chứng minh behavior race condition dưới nhiều worker thật.
- Chưa có production verification cho Redis, queue worker, mail transport hoặc database engine khác SQLite.
- `order_code` giảm khả năng đoán ID tuần tự nhưng không phải cơ chế phân quyền; ownership policy vẫn là lớp bắt buộc.

## Kết luận review hiện tại

**9/9 checklist item đã có implementation tương ứng và test hồi quy cho các nhánh HTTP quan trọng. Không còn known defect nào trong phạm vi checklist này.**

Các giới hạn bên dưới là phần cần kiểm chứng ở môi trường gần production, không phải lỗi chưa fix trong source:

- Concurrent requests với nhiều worker và database engine production.
- Retention/cleanup cho bảng `idempotency_keys`.
- Redis, queue worker, mail transport, monitoring và deployment runtime.
