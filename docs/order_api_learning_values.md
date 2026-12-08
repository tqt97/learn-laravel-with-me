# Giá trị nổi bật và kiến thức học được từ Order API

Tài liệu này trả lời một câu hỏi khác với architecture guide: **sau bài này, người học thực sự đã chạm vào những năng lực nào và giá trị của chúng tăng dần ra sao?**

Đây không phải bảng liệt kê công nghệ. Mỗi level gắn với một rủi ro nghiệp vụ cụ thể, bằng chứng trong source và giới hạn mà code hiện tại chưa chứng minh.

## Bản đồ giá trị theo level

| Level | Năng lực | Giá trị nghiệp vụ chính |
| --- | --- | --- |
| 0 | Laravel foundation | Tạo API, validate input, migrate schema, factory và test data |
| 1 | CRUD có contract | Client biết request/response nào hợp lệ, lỗi nào có thể xử lý |
| 2 | Tách kiến trúc | Business rule không bị nhốt trong Controller và có thể test độc lập |
| 3 | Domain modeling | Trạng thái đơn hàng không bị đổi tùy ý; ownership và audit rõ ràng |
| 4 | Transaction và money correctness | Không bán vượt tồn kho, không tạo order dở dang, tiền không sai vì float |
| 5 | Concurrency và idempotency | Retry, double-click và request đồng thời không tạo tác động lặp |
| 6 | Async và lifecycle operations | Email/audit không khóa request; đơn hết hạn được xử lý tự động |
| 7 | Security và resilience | Giảm privilege escalation, DoS input, ID enumeration và N+1 |
| 8 | Testing và vận hành | Có cách chứng minh hành vi và biết giới hạn production |

## Level 0 — Laravel foundation

Năng lực nền tảng gồm route, middleware, Form Request, Eloquent model, migration, factory, API Resource và Pest feature test.

Giá trị học được không chỉ là “biết CRUD”, mà là biết đặt đúng trách nhiệm vào đúng điểm vào của Laravel:

- `routes/api.php` định nghĩa boundary và middleware.
- `StoreOrderRequest`, `UpdateOrderRequest`, `IndexOrderRequest` kiểm soát input trước business logic.
- Migration mô tả schema; factory tạo fixture có ý nghĩa.
- `OrderResource` giữ JSON response ổn định thay vì trả thẳng model tùy tiện.

**Bằng chứng:** `routes/api.php`, `app/Http/Requests/`, `app/Models/`, `database/migrations/`, `database/factories/`, `app/Http/Resources/`, `tests/Feature/`.

## Level 1 — CRUD có API contract

CRUD chỉ đáng giá khi có contract rõ ràng:

- `POST /api/orders` trả `201` khi tạo thành công.
- `GET` chỉ trả order của user hiện tại.
- `PATCH` trả lỗi validation hoặc lỗi nghiệp vụ có mã ổn định.
- `DELETE` dùng soft delete và trả `204`.
- Pagination có `per_page` tối đa `100`; status filter chỉ nhận enum hợp lệ.

**Bài học:** HTTP status, JSON error, persisted state và side effects đều là một phần contract. Endpoint trả `200` nhưng không lưu order đúng vẫn là endpoint hỏng.

## Level 2 — Tách kiến trúc để business rule có chỗ đứng

Luồng chính là:

`Controller → Form Request → DTO → OrderService → Model/Resource`

Controller điều phối HTTP và authorization. DTO tạo ranh giới type-safe. `OrderService` nắm nghiệp vụ nhiều bước. Pricing được chia thành các pipe nhỏ.

**Giá trị:** khi rule “trừ kho + tính tiền + tạo order + phát event” thay đổi, Controller không thành một method khổng lồ; khi test, có thể kiểm tra failure path mà không mô phỏng toàn bộ HTTP parsing.

**Bằng chứng:** `app/DTOs/`, `app/Services/OrderService.php`, `app/Pipelines/Pricing/`, `app/Http/Controllers/Api/OrderController.php`.

## Level 3 — Domain modeling: trạng thái, quyền và audit

`OrderStatus` không chỉ là string. Nó là state machine:

- `pending → paid → shipped → returned`.
- `pending/paid → cancelled`.
- Trạng thái terminal không được chuyển tiếp tùy tiện.
- User public không tự gửi `paid` hoặc `shipped` qua API; các status nhạy cảm cần flow thanh toán/vận hành riêng.
- `cancel_reason` bắt buộc, tối đa `255` ký tự, khi cancel/return.
- Chỉ owner được xem/cập nhật order; chỉ order `pending` hoặc `cancelled` được xóa.

`OrderHistory` lưu actor, trạng thái cũ/mới và note. Đây là bước chuyển từ “record có status” sang “lifecycle có trách nhiệm và khả năng giải trình”.

**Bằng chứng:** `app/Enums/OrderStatus.php`, `app/Policies/OrderPolicy.php`, `app/Http/Requests/UpdateOrderRequest.php`, `app/Listeners/LogOrderStatusHistory.php`.

## Level 4 — Transaction, lock và tính tiền đúng

### Chống overselling

`createOrder()` thực hiện trong một transaction, lấy product bằng `lockForUpdate()`, kiểm tra stock và decrement trong cùng boundary. Product IDs được sort trước khi lock.

Điều này giải quyết hai rủi ro:

1. Hai request không cùng nhìn thấy một stock rồi cùng bán vượt số lượng.
2. Hai transaction khóa nhiều product theo thứ tự khác nhau ít có nguy cơ deadlock hơn.

`restoreStock()` cũng lock product theo thứ tự ổn định khi cancel/return/delete.

### Không tạo order nửa chừng

Nếu thiếu stock, lỗi pricing hoặc lỗi persistence xảy ra, transaction rollback cả stock và order. Đây là invariant quan trọng hơn việc chỉ catch exception để response đẹp.

### Tiền không dùng float

Giá được đổi thành integer minor units trong `OrderPricingContext`; voucher, shipping và tax đều tính bằng số nguyên rồi format thành decimal string khi lưu/response.

**Bằng chứng:** `app/Services/OrderService.php`, `app/Pipelines/Pricing/OrderPricingContext.php`, migration và test pricing/insufficient stock.

## Level 5 — Idempotency và concurrency safety

Đây là điểm khác biệt rõ nhất giữa CRUD demo và API có thể chịu retry.

`EnsureIdempotency` lưu reservation vào bảng `idempotency_keys` với unique key theo owner, fingerprint payload và trạng thái `processing/completed`:

- Cùng key + cùng payload: replay response cũ.
- Cùng key + payload khác: `409 Conflict`.
- Request fail validation: reservation được giải phóng để client sửa payload và retry.
- Hai request đồng thời: unique constraint và `lockForUpdate()` ngăn tạo hai order cho cùng key.
- Response được lưu persistent, không phụ thuộc cache còn tồn tại.

**Giá trị nghiệp vụ:** double-click, mobile retry, reverse proxy retry hoặc client timeout không tự động biến thành hai đơn hàng.

**Bằng chứng:** `app/Http/Middleware/EnsureIdempotency.php`, `app/Models/IdempotencyKey.php`, migration `create_idempotency_keys_table` và các test idempotency.

**Giới hạn:** bảng idempotency chưa có cleanup/retention policy; production cần quyết định TTL, archive hoặc job dọn record. Runtime concurrency load test trên database production vẫn chưa được thực hiện.

## Level 6 — Async processing và vận hành vòng đời

Event chỉ được dispatch sau commit (`DB::afterCommit()`), rồi queued listeners xử lý email, status notification và audit. Request tạo order không phải tự gánh toàn bộ side effect.

`orders:cancel-expired` dùng `chunkById(100)` và gọi lại service chung để lock order, đổi status, hoàn kho và ghi audit. Scheduler gọi command theo lịch.

**Bài học:** queue không thay thế transaction; event phải không chạy trước khi dữ liệu commit; command tự động phải tái sử dụng business service thay vì copy logic.

**Bằng chứng:** `app/Events/`, `app/Listeners/`, `app/Console/Commands/CancelExpiredOrders.php`, `routes/console.php`.

**Giới hạn:** local có database queue; production cần verify worker, retry, failed jobs, mail transport và monitoring.

## Level 7 — Security, performance và resilience

Các lớp bảo vệ hiện có:

- Sanctum Bearer token và rate limit cho login, tạo token, tạo order.
- Policy ownership; không tin `user_id` từ request.
- Validation `distinct`, quantity `1..100`, pagination `1..100`.
- `order_code` làm route key, giảm việc đoán ID tuần tự; policy vẫn là lớp bảo vệ thật.
- Eager loading `items.product` và stable pagination bằng `created_at` + `id`.
- `preventLazyLoading` ở non-production để bắt N+1 sớm.

**Bài học:** security không phải một middleware duy nhất. Nó là tổng của authentication, authorization, validation, rate limiting, database constraint và response contract.

## Level 8 — Testing và cách chứng minh giá trị

Feature tests bao phủ auth, validation, ownership, state transition, pricing, stock failure, idempotency, rate limit, queue dispatch, pagination, cancellation và audit.

```bash
php artisan test --compact
vendor/bin/pint --dirty --format agent
```

Khi báo cáo kết quả, phân biệt:

- **Đã chứng minh bằng test:** behavior có fixture và assertion.
- **Đã kiểm tra tĩnh:** route, source, migration, config hoặc command.
- **Chưa chứng minh runtime:** HTTP server thật, concurrent workers, production DB/Redis/mail/queue.

## Thông điệp cuối

Lộ trình giá trị của project là:

`CRUD → contract → architecture → domain invariants → transaction → concurrency/idempotency → async operations → production thinking`

Mỗi bước nâng cấp không chỉ thêm code, mà loại bỏ một loại rủi ro nghiệp vụ thật.

