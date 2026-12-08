# Tài Liệu Đối Chứng: Xây Dựng Hệ Thống Order API Chuẩn Senior Trong Laravel

Tài liệu này tổng hợp toàn bộ kiến trúc, kỹ thuật và luồng nghiệp vụ cho hệ thống quản lý đơn hàng (**Order Management API**) trên nền tảng **Laravel 13 & PHP 8.3+**, được chia thành 4 cấp độ triển khai từ cơ bản đến nâng cao để dễ dàng tra cứu, áp dụng và đối chứng.

Nếu cần nhìn theo lộ trình năng lực thay vì theo cấu trúc triển khai, đọc thêm [Bản đồ giá trị và kiến thức học được](docs/order_api_learning_values.md). Checklist review hợp nhất nằm tại [docs/checklist_error.md](docs/checklist_error.md).

---

## Tổng Quan Kiến Trúc & Luồng Xử Lý

Một request tạo đơn hàng (`POST /api/orders`) sẽ đi qua các lớp bảo vệ và xử lý theo thứ tự sau:

1. **Authentication:** `POST /api/login` cấp Sanctum Bearer Token; các request sau gửi token qua `Authorization`.
2. **Routing & Middleware:** `auth:sanctum` (Xác thực) $\rightarrow$ `throttle:create-order` (Chống spam) $\rightarrow$ `EnsureIdempotency` (Chống tạo trùng đơn).
3. **Validation:** `StoreOrderRequest` kiểm tra dữ liệu đầu vào.
4. **Data Transfer:** `CreateOrderDTO` đóng gói dữ liệu an toàn kiểu (Type-safe).
5. **Business Logic (`OrderService`):**
   * Chạy trong `DB::transaction`.
   * Sắp xếp ID & khóa dòng sản phẩm bằng `lockForUpdate()`.
   * Kiểm tra & trừ tồn kho (bắn `InsufficientStockException` nếu hết hàng).
   * Chạy **Pricing Pipeline** tính Voucher, Phí ship, Thuế VAT.
   * Lưu `Order` & `OrderItem`.
   * Bắn Event `OrderCreated` sau khi `DB::afterCommit()`.
6. **Async Processing (Queue):** Listener nhận Event, đẩy việc gửi Email và ghi Audit Log vào queue. Local mặc định dùng database queue; production có thể chuyển sang Redis.
7. **Response:** `OrderResource` định dạng dữ liệu JSON chuẩn RESTful trả về Client.

---

## Quick Start: Login, Lấy Token Và Tạo Order

Phần này là flow kiểm thử thủ công tối thiểu bằng cURL hoặc Postman. API cần login trước để nhận Sanctum token.

### 1. Chuẩn bị database và user mẫu

Nếu database local có thể reset:

```bash
php artisan migrate:fresh --seed
```

Lệnh này tạo user mẫu:

```text
email: test@example.com
password: password
```

Không nên chạy `db:seed` lặp trên database đã có dữ liệu vì seeder hiện tại tạo user mẫu với email cố định. Với database mới hoặc database local có thể reset, dùng lại `migrate:fresh --seed`.

### 2. Chạy ứng dụng và login

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Terminal khác:

```bash
curl -X POST http://127.0.0.1:8000/api/login -H "Accept: application/json" -H "Content-Type: application/json" -d '{"email":"test@example.com","password":"password","token_name":"local-testing"}'
```

Response có dạng:

```json
{"token":"1|...","token_type":"Bearer"}
```

Copy giá trị token vào biến shell:

TOKEN='1|...'

Trong Postman chọn Authorization > Bearer Token và dán token.

### 3. Kiểm tra token và tạo order

```bash
curl http://127.0.0.1:8000/api/user -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

Sau khi migrate:fresh --seed, product đầu tiên thường có ID 1:

```bash
curl -X POST http://127.0.0.1:8000/api/orders -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -H "Idempotency-Key: order-test-001" -d '{"shipping_address":"123 Nguyen Hue, TP.HCM","items":[{"product_id":1,"quantity":2}]}'
```

Request thành công trả HTTP 201. Gửi lại cùng payload và cùng Idempotency-Key sẽ replay response cũ; dùng cùng key cho payload khác sẽ trả 409.

### 4. Đọc, cập nhật và hủy order

```bash
curl http://127.0.0.1:8000/api/orders -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
ORDER_CODE='copy-order_code-from-create-response'
curl "http://127.0.0.1:8000/api/orders/$ORDER_CODE" -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
curl -X PATCH "http://127.0.0.1:8000/api/orders/$ORDER_CODE" -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -d '{"status":"cancelled","cancel_reason":"Khách yêu cầu hủy"}'
```

User khác không thể đọc hoặc cập nhật order không thuộc quyền sở hữu; API trả 403.

### 5. Chạy test tự động

```bash
php artisan test --compact
php artisan test --compact tests/Feature/OrderApiTest.php
php artisan test --compact tests/Feature/OrderSeniorFeaturesTest.php
```

Trong Pest feature test không cần gọi login thật; dùng:

```php
$this->actingAs($user, 'sanctum');
```

Đây là authentication helper của test, không phải Bearer token dùng trong cURL/Postman.

## Vận Hành Local

### Queue worker

Local checkout dùng database queue theo .env.example:

```bash
php artisan queue:work database --sleep=3 --tries=3 --timeout=90
```

Nếu không chạy worker, listener queued sẽ nằm trong bảng jobs và email/audit async chưa được xử lý.

Kiểm tra failed jobs:

```bash
php artisan queue:failed
php artisan queue:retry all
php artisan queue:flush
```

### Scheduler

Chạy scheduler liên tục trong local:

```bash
php artisan schedule:work
```

Hoặc chạy một lần:

```bash
php artisan schedule:run
php artisan orders:cancel-expired
```

Scheduled task hiện tại là orders:cancel-expired mỗi phút với withoutOverlapping.

### Command catalog

```bash
# Setup/schema
php artisan migrate
php artisan migrate:status
php artisan migrate:fresh --seed       # destructive, local only
php artisan db:show
php artisan db:table orders

# API/routes/config
php artisan route:list --path=api --except-vendor
php artisan schedule:list
php artisan config:show queue.default
php artisan config:show cache.default
php artisan optimize:clear

# Test/quality
php artisan test --compact
php artisan test --compact tests/Feature/OrderApiTest.php
php artisan test --compact tests/Feature/OrderSeniorFeaturesTest.php
vendor/bin/pint --dirty --format agent
```

## API Contract Summary

| Method | Endpoint | Authentication | Contract |
| --- | --- | --- | --- |
| POST | /api/login | Public, 5 requests/minute by email + IP | Cấp token đầu tiên |
| GET | /api/user | auth:sanctum | Trả user hiện tại |
| POST | /api/tokens/create | auth:sanctum, 10 requests/minute/user | Cấp secondary token |
| GET | /api/orders | auth:sanctum | Danh sách order của user |
| POST | /api/orders | auth:sanctum, throttle + idempotency | Tạo order |
| GET | /api/orders/{order_code} | auth:sanctum + policy | Xem order của owner |
| PATCH/PUT | /api/orders/{order_code} | auth:sanctum + policy | Cập nhật order |
| DELETE | /api/orders/{order_code} | auth:sanctum + policy | Soft-delete order |

HTTP behavior:

```text
201  tạo order thành công
200  đọc hoặc cập nhật thành công
204  soft-delete thành công
401  thiếu hoặc sai Sanctum token
403  user không sở hữu order
409  idempotency key đang xử lý hoặc khác payload
422  validation, business rule hoặc stock failure
429  vượt rate limit
```

Validation và business guard quan trọng:

- `items.*.product_id` phải `distinct`; mỗi `quantity` nằm trong `1..100`.
- `per_page` nằm trong `1..100`; giá trị lớn hơn trả `422` trước khi chạy query.
- Public user chỉ được gửi `cancelled` hoặc `returned`; `paid` và `shipped` không được client tự xác nhận.
- `cancel_reason` bắt buộc, tối đa `255` ký tự khi chuyển sang `cancelled` hoặc `returned`.
- `shipping_address` chỉ được sửa khi order đang `pending`.
- `/api/orders/{order_code}` dùng mã đơn làm route key; ownership policy vẫn quyết định quyền truy cập.

Bản đối chiếu 9 lỗi bảo mật/edge case và test oracle nằm ở [checklist review hợp nhất](docs/checklist_error.md).

## Runbook Local: Chạy Từ Đầu Đến Cuối

Mở hai hoặc ba terminal:

    Terminal A: HTTP server
    Terminal B: queue worker hoặc cURL
    Terminal C: scheduler khi kiểm tra auto-cancel

### Bước 0 — Kiểm tra prerequisites

Chạy từ thư mục project:

    pwd
    php -v
    composer --version
    php -m | grep -E 'PDO|pdo_sqlite|sqlite3'

Kết quả cần có PHP 8.3+, Composer và SQLite extension. Nếu thiếu SQLite, bật pdo_sqlite và sqlite3 cho PHP CLI rồi chạy lại.

### Bước 1 — Cài dependencies và tạo environment

    composer install
    cp .env.example .env
    php artisan key:generate

Nếu .env đã tồn tại, không ghi đè bằng cp. Kiểm tra:

    php artisan config:show app.url
    php artisan config:show database.default
    php artisan config:show queue.default
    php artisan config:show cache.default

Giá trị local mong đợi:

    APP_URL=http://localhost:8000
    DB_CONNECTION=sqlite
    QUEUE_CONNECTION=database
    CACHE_STORE=database

### Bước 2 — Tạo database và migrate

Database mới:

    touch database/database.sqlite
    php artisan migrate --force

Reset toàn bộ dữ liệu demo:

    php artisan migrate:fresh --seed

Không chạy migrate:fresh trên staging/production. Kiểm tra schema:

    php artisan migrate:status
    php artisan db:table orders
    php artisan db:table order_items
    php artisan db:table idempotency_keys

Seeder demo tạo:

    email: test@example.com
    password: password

Không chạy db:seed lặp trên database đã có dữ liệu vì user demo dùng email cố định.

### Bước 3 — Kiểm tra route và scheduler

    php artisan route:list --path=api --except-vendor
    php artisan schedule:list

Cần thấy các route login, user, tokens/create và đầy đủ CRUD orders. Scheduler cần có orders:cancel-expired mỗi phút.

### Bước 4 — Chạy HTTP server

Terminal A:

    php artisan serve --host=127.0.0.1 --port=8000

Kiểm tra:

    curl -i http://127.0.0.1:8000/up

Nếu port 8000 bận:

    php artisan serve --host=127.0.0.1 --port=8001

Khi đó thay base URL thành http://127.0.0.1:8001.

### Bước 5 — Login và lưu token

Terminal B:

    BASE_URL=http://127.0.0.1:8000
    curl -sS -X POST "$BASE_URL/api/login" \
      -H "Accept: application/json" \
      -H "Content-Type: application/json" \
      -d '{"email":"test@example.com","password":"password","token_name":"local-testing"}'

Copy token thật trong response rồi gán:

    TOKEN='1|paste-the-real-token-here'

Không dùng literal 1|... khi gọi API vì ký tự pipe có ý nghĩa trong shell.

Kiểm tra identity:

    curl -sS "$BASE_URL/api/user" \
      -H "Accept: application/json" \
      -H "Authorization: Bearer $TOKEN"

### Bước 6 — Tạo và replay order

    curl -i -X POST "$BASE_URL/api/orders" \
      -H "Accept: application/json" \
      -H "Content-Type: application/json" \
      -H "Authorization: Bearer $TOKEN" \
      -H "Idempotency-Key: order-test-001" \
      -d '{"shipping_address":"123 Nguyen Hue, TP.HCM","items":[{"product_id":1,"quantity":2}]}'

Expected: HTTP 201, order_code, status pending và items. Product 1 thường tồn tại sau migrate:fresh --seed.

Gửi lại đúng payload và đúng key. Expected: HTTP 201 và X-Idempotent-Replayed: true. Đổi address hoặc quantity với cùng key phải trả HTTP 409.

### Bước 7 — Chạy queue worker

Terminal B hoặc C:

    php artisan queue:work database --sleep=3 --tries=3 --timeout=90

Worker xử lý SendOrderConfirmationEmail, SendOrderStatusNotification và LogOrderStatusHistory. Kiểm tra failed jobs:

    php artisan queue:failed
    php artisan queue:retry all
    php artisan queue:flush

### Bước 8 — Chạy scheduler và auto-cancel

Terminal C:

    php artisan schedule:work

Chạy command một lần:

    php artisan orders:cancel-expired

Command chỉ xử lý order pending có expires_at nhỏ hơn thời điểm hiện tại; sau đó chuyển cancelled, hoàn stock và ghi audit history với changed_by null.

### Bước 9 — Chạy automated tests

    php artisan test --compact
    php artisan test --compact tests/Feature/OrderApiTest.php
    php artisan test --compact tests/Feature/OrderSeniorFeaturesTest.php
    vendor/bin/pint --dirty --format agent

Trong Pest dùng actingAs($user, 'sanctum'); không cần gọi login HTTP hoặc tạo token thật.

## Troubleshooting

### createToken() on null

Đang gọi tokens/create khi chưa authenticate. Token đầu tiên phải lấy bằng login; tokens/create chỉ cấp secondary token cho user đã có Bearer token.

### 401 Unauthorized

Kiểm tra TOKEN có token thật hay chưa và header có đúng dạng Authorization: Bearer TOKEN hay chưa.

### Email hoặc audit chưa xuất hiện

Local dùng database queue. Chạy queue:work và kiểm tra queue:failed. Test suite dùng queue sync nên test pass không thay thế worker thật.

### orders:cancel-expired không hủy order

Order phải có status pending, expires_at khác null và expires_at nằm trong quá khứ. Kiểm tra database rồi chạy command trực tiếp.

### Không thể dùng migrate:fresh

Đây là lệnh phá dữ liệu local. Nếu cần giữ dữ liệu, chỉ dùng migrate và migrate:status.

## Cấp Độ 1: Nền Tảng & Clean Architecture (Junior $\rightarrow$ Middle)

Mục tiêu ở cấp độ này là thoát khỏi kiểu viết "Fat Controller" (nhồi nhét mọi thứ vào Controller), tách bạch rõ ràng trách nhiệm của từng lớp.

### 1. Thiết kế Database & Models
* **3 bảng cốt lõi:** `products`, `orders`, `order_items`.
* **Kiểu dữ liệu tiền tệ:** Database dùng `decimal(12, 2)`; pricing pipeline tính bằng integer minor units rồi format lại thành decimal string để tránh sai số dấu phẩy động.
* **Khóa ngoại:** `order_items.order_id` dùng `cascadeOnDelete()`, nhưng `product_id` **không** dùng `cascadeOnDelete()` để bảo toàn lịch sử đơn hàng nếu sản phẩm bị xóa.
* **Index:** Đánh index cho các cột hay lọc như `status` và cặp `(status, expires_at)`.
* **Data Seeding:** Sử dụng `ProductFactory` kèm custom state `outOfStock()` để tạo dữ liệu mẫu nhanh chóng cho việc test.

### 2. Phân lớp Clean Code
| Thành phần | Vị trí | Trách nhiệm chính |
| :--- | :--- | :--- |
| **Form Request** | `app/Http/Requests/` | Validate dữ liệu đầu vào (`StoreOrderRequest`, `UpdateOrderRequest`), tách logic validate khỏi Controller. |
| **DTO** | `app/DTOs/` | Dùng `readonly class` (PHP 8.2+) đóng gói dữ liệu (`CreateOrderDTO`, `UpdateOrderDTO`) giúp Service không phụ thuộc vào HTTP Request. |
| **Service** | `app/Services/OrderService.php` | Chứa toàn bộ nghiệp vụ CRUD, xử lý giao dịch và tính toán. |
| **API Resource** | `app/Http/Resources/OrderResource.php` | Định dạng JSON trả về, ẩn cột nhạy cảm, dùng `$this->whenLoaded()` để tránh vô tình gây N+1 Query. |
| **Controller** | `app/Http/Controllers/Api/OrderController.php` | Giữ cực mỏng (Thin Controller), chỉ điều phối Request $\rightarrow$ DTO $\rightarrow$ Service $\rightarrow$ Resource và trả đúng HTTP Status (`200`, `201`, `204`). |

> **Lưu ý về Repository Pattern:** Trong Laravel hiện đại, Eloquent đã rất mạnh. Không cần tạo Repository nếu chỉ bọc lại các hàm CRUD đơn giản; chỉ nên thêm khi có nhiều câu query phức tạp cần tái sử dụng hoặc yêu cầu Mocking nghiêm ngặt.

---

## Cấp Độ 2: An Toàn Dữ Liệu & Nghiệp Vụ Thực Tế (Middle)

Mục tiêu ở cấp độ này là đảm bảo dữ liệu không bao giờ bị sai lệch khi có nhiều người dùng thao tác cùng lúc và đáp ứng đúng quy trình thương mại điện tử.

### 1. Chống Race Condition & Deadlock khi trừ kho
* **Vấn đề:** 2 người cùng mua sản phẩm cuối cùng trong kho tại cùng 1 giây dẫn đến tồn kho bị âm.
* **Giải pháp:**
  1. Bọc toàn bộ luồng tạo đơn trong `DB::transaction()`.
  2. Lấy danh sách `product_id` và **sắp xếp tăng dần** (`sort($productIds)`) trước khi khóa để chống **Deadlock**.
  3. Dùng `Product::whereIn('id', $productIds)->lockForUpdate()->get()` để khóa dòng dữ liệu cho đến khi Transaction hoàn tất.
  4. Dùng `$product->decrement('stock', $quantity)` để trừ kho an toàn.

### 2. Custom Exceptions chuẩn RESTful
* Tạo `InsufficientStockException` và `InvalidOrderStatusTransitionException`.
* Tự định nghĩa hàm `render(Request $request): JsonResponse` ngay trong Exception để Laravel tự động trả về mã `422 Unprocessable Entity` kèm mã lỗi (`INSUFFICIENT_STOCK`, `INVALID_STATUS_TRANSITION`) mà không cần `try-catch` ở Controller.

### 3. State Machine với PHP Enum (`OrderStatus`)
* Không dùng chuỗi cứng (`'pending'`, `'cancelled'`). Sử dụng PHP Backed Enum `OrderStatus` gồm: `PENDING`, `PAID`, `SHIPPED`, `CANCELLED`, `RETURNED`.
* Cài đặt hàm `canTransitionTo(self $newStatus): bool` để kiểm soát luồng trạng thái hợp lệ:
  * `PENDING` $\rightarrow$ `PAID`, `CANCELLED`
  * `PAID` $\rightarrow$ `SHIPPED`, `CANCELLED`
  * `SHIPPED` $\rightarrow$ `RETURNED`
  * `CANCELLED` & `RETURNED` $\rightarrow$ Không thể chuyển ngược lại.
* Public Order API chỉ nhận `cancelled` và `returned` từ user; `paid`/`shipped` là các trạng thái nhạy cảm cần payment/fulfillment flow riêng, không để client tự xác nhận.
* `cancel_reason` là bắt buộc khi request chuyển sang `cancelled` hoặc `returned`; địa chỉ giao hàng chỉ được sửa khi order còn `pending`.
* Route model binding dùng `order_code`, nhưng policy ownership vẫn là lớp phân quyền bắt buộc; đổi URL key không thay thế authorization.

### 4. Nghiệp vụ bổ sung thực tế
* **Soft Deletes:** Thêm `deleted_at` vào bảng `orders` để không bao giờ mất dữ liệu kế toán khi xóa.
* **Mã đơn hàng (`order_code`):** Sinh mã duy nhất dạng `ORD-YYYYMMDD-XXXXXX` thay vì để lộ `id` tự tăng.
* **Hoàn kho tự động & Lý do (`cancel_reason`):** Khi đơn hàng chuyển sang `CANCELLED` hoặc `RETURNED`, hệ thống tự động cộng lại `stock` cho sản phẩm và lưu lại lý do.

---

## Cấp Độ 3: Bảo Mật, Hiệu Năng & Bất Đồng Bộ (Middle $\rightarrow$ Senior)

Mục tiêu ở cấp độ này là bảo vệ API, tối ưu tốc độ truy vấn Database và tách các tác vụ nặng ra khỏi luồng phản hồi chính.

### 1. Xác thực & Phân quyền
* **Laravel Sanctum:** `POST /api/login` cấp token đầu tiên và được giới hạn 5 lần/phút theo email + IP; toàn bộ route `/api/orders` dùng middleware `auth:sanctum` (Bearer Token).
* **Authorization (`OrderPolicy`):** Kiểm tra quyền sở hữu (`$user->id === $order->user_id`) thông qua `Gate::authorize()` ở Controller. Trả về `403 Forbidden` nếu user cố tình xem/sửa/xóa đơn của người khác.

### 2. Tối ưu Database (Chống N+1 Query)
* Khi lấy danh sách đơn hàng (`index`), luôn sử dụng Eager Loading: `Order::with('items.product')->paginate()`.
* Khi lấy giá sản phẩm trong `createOrder`, dùng 1 câu `whereIn()->get()->keyBy('id')` thay vì truy vấn bên trong vòng lặp `foreach`.

### 3. Events, Queues & Email thông báo
* **Tách luồng bằng Events:** Bắn `OrderCreated` (khi tạo đơn) và `OrderStatusChanged` (khi đổi trạng thái).
* **An toàn giao dịch:** Luôn gọi Event bên trong `DB::afterCommit()` để đảm bảo chỉ gửi email khi dữ liệu đã thực sự lưu thành công vào Database.
* **Xử lý bất đồng bộ (Queues):** Các Listener (`LogOrderStatusHistory`, `SendOrderConfirmationEmail`, `SendOrderStatusNotification`) implement `ShouldQueue` và khai báo `$tries = 3`. Local checkout hiện dùng database queue; production nên chuyển `QUEUE_CONNECTION=redis` sau khi Redis đã được provision.

---

## Cấp Độ 4: Chuẩn Senior / Production-Ready

Mục tiêu ở cấp độ này là giải quyết các bài toán khó về độ tin cậy, khả năng mở rộng (Scalability) và kiểm thử tự động.

### 1. Idempotency Key (Chống đặt trùng đơn)
* **Bài toán:** Mạng lag khiến Client bấm đặt hàng 2 lần hoặc tự retry request.
* **Giải pháp:** Middleware `EnsureIdempotency` đọc header `Idempotency-Key`, dùng bảng `idempotency_keys` với unique `(owner, key_hash)` và transaction để reserve request, kiểm tra fingerprint của payload, rồi lưu response thành công để replay bền vững. Request trùng lặp sẽ nhận kết quả cũ kèm header `X-Idempotent-Replayed: true`; cùng key nhưng khác payload trả `409`.

### 2. Pricing Pipeline (Thiết kế mở rộng tính giá)
* **Bài toán:** Logic tính giá (Voucher, Phí ship, Thuế VAT) ngày càng phức tạp, dễ làm phình to `OrderService`.
* **Giải pháp:** Sử dụng `Illuminate\Pipeline\Pipeline` đẩy đối tượng `OrderPricingContext` qua các trạm độc lập:
  1. `ApplyVoucherPipe` (Giảm giá theo mã, ví dụ `SALE10` giảm 10%).
  2. `CalculateShippingPipe` (Miễn phí ship từ 500k, dưới 500k tính 30k).
  3. `CalculateTaxAndTotalPipe` (Thuế VAT 8% và tính `grandTotal`).
* **Lưu trữ minh bạch:** Lưu đầy đủ 4 cột `subtotal`, `discount_amount`, `shipping_fee`, `tax_amount` vào bảng `orders` và trả về qua `OrderResource`.

### 3. Tự động hủy đơn quá hạn thanh toán (Stock Reservation)
* **Bài toán:** Khách tạo đơn `PENDING` nhưng không thanh toán, gây chiếm dụng tồn kho ảo.
* **Giải pháp:**
  * Lưu thời điểm hết hạn `expires_at` (ví dụ: sau 15 phút).
  * Viết Artisan Command `orders:cancel-expired` dùng `chunkById(100)` để tránh tràn RAM, gọi lại `OrderService::updateOrder()` để hủy đơn và hoàn kho.
  * Đăng ký chạy tự động mỗi phút trong `routes/console.php` với `->everyMinute()->withoutOverlapping()`.

### 4. Order Audit Log (Truy vết lịch sử)
* Tạo bảng `order_histories` (`order_id`, `changed_by`, `from_status`, `to_status`, `note`, `created_at`).
* Listener `LogOrderStatusHistory` tự động lắng nghe Event `OrderStatusChanged` để ghi vết mọi thay đổi (nếu `changed_by` là `null` nghĩa là do Cronjob hệ thống tự hủy).

### 5. Rate Limiting & Automated Testing
* **Rate Limiting:** Cấu hình `RateLimiter::for('create-order')` trong `AppServiceProvider` giới hạn 10 request/phút/user, gắn middleware `throttle:create-order` để chống bot spam làm cạn kho.
* **Automated Feature Testing:** Sử dụng `RefreshDatabase`, `Event::fake()`, `ProductFactory` để viết test tự động chứng minh:
  * Idempotency Key chặn tạo trùng đơn và không trừ kho 2 lần.
  * Command `orders:cancel-expired` hủy đúng đơn quá hạn, hoàn đúng số lượng kho và ghi đủ Audit Log.

---

## Triển Khai

Repository chưa chứa Docker image, web-server config, CI deployment workflow hoặc Laravel Cloud configuration. Checklist này mô tả cách triển khai trên PHP host hoặc managed Laravel platform; không phải bằng chứng deployment production đã chạy.

### 1. Chuẩn bị server

Server cần PHP 8.3+, Composer, database driver tương ứng và web server trỏ document root vào public/. Không expose repository root hoặc file .env.

### 2. Cài code và dependencies

    composer install --no-dev --optimize-autoloader
    php artisan key:generate

Không chạy key:generate trên app đã có APP_KEY production. APP_KEY phải được lưu trong secret manager.

### 3. Cấu hình production environment

Tối thiểu:

    APP_ENV=production
    APP_DEBUG=false
    APP_URL=https://your-domain.example
    DB_CONNECTION=sqlite
    QUEUE_CONNECTION=database
    CACHE_STORE=database
    MAIL_MAILER=production-mail-transport

Nếu dùng Redis, chỉ đổi queue/cache sau khi Redis đã provision và kiểm tra connectivity. Mail transport phải được cấu hình thật; local .env.example dùng log mailer.

### 4. Migrate và build cache

    php artisan migrate --force
    php artisan storage:link
    php artisan config:clear
    php artisan config:cache
    php artisan route:cache
    php artisan optimize

Không dùng migrate:fresh trong deployment.

### 5. Queue process

Chạy dưới Supervisor, systemd hoặc process manager:

    php artisan queue:work database --sleep=3 --tries=3 --timeout=90

Sau deployment có thể restart worker:

    php artisan queue:restart

Theo dõi jobs, failed_jobs, queue:failed và application logs.

### 6. Scheduler cron

Đăng ký một cron mỗi phút:

    * * * * * cd /var/www/order-api && php artisan schedule:run >> /dev/null 2>&1

Kiểm tra lịch:

    php artisan schedule:list

### 7. Verification sau deployment

    php artisan about
    php artisan migrate:status
    php artisan route:list --path=api --except-vendor
    php artisan schedule:list
    php artisan test --compact

Sau đó smoke test login, user, create order, replay idempotency và cancel-expired trên target environment. Local SQLite test không chứng minh HTTP server, mail delivery, Redis, concurrent database load hoặc rollback behavior production.

## Phụ Lục: Cấu Trúc Thư Mục & Lệnh Vận Hành

### Cấu trúc các file chính trong dự án
```text
app/
├── Console/Commands/CancelExpiredOrders.php
├── DTOs/
│   ├── CreateOrderDTO.php
│   └── UpdateOrderDTO.php
├── Enums/OrderStatus.php
├── Events/
│   ├── OrderCreated.php
│   └── OrderStatusChanged.php
├── Exceptions/
│   ├── InsufficientStockException.php
│   └── InvalidOrderStatusTransitionException.php
├── Http/
│   ├── Controllers/Api/
│   │   ├── AuthController.php
│   │   └── OrderController.php
│   ├── Middleware/EnsureIdempotency.php
│   ├── Requests/
│   │   ├── IndexOrderRequest.php
│   │   ├── LoginRequest.php
│   │   ├── StoreOrderRequest.php
│   │   └── UpdateOrderRequest.php
│   └── Resources/OrderResource.php
├── Listeners/
│   ├── LogOrderStatusHistory.php
│   ├── SendOrderConfirmationEmail.php
│   └── SendOrderStatusNotification.php
├── Mail/
│   ├── OrderConfirmationMail.php
│   └── OrderStatusUpdatedMail.php
├── Models/
│   ├── IdempotencyKey.php
│   ├── Order.php
│   ├── OrderHistory.php
│   ├── OrderItem.php
│   └── Product.php
├── Pipelines/Pricing/
│   ├── ApplyVoucherPipe.php
│   ├── CalculateShippingPipe.php
│   ├── CalculateTaxAndTotalPipe.php
│   └── OrderPricingContext.php
├── Policies/OrderPolicy.php
└── Services/OrderService.php
```

### Các lệnh vận hành & kiểm thử cần nhớ
```bash
# Chạy toàn bộ Migration
php artisan migrate

# Chạy Queue Worker để xử lý gửi Email bất đồng bộ
php artisan queue:work

# Chạy Task Scheduler ở môi trường Local (tự động hủy đơn quá hạn mỗi phút)
php artisan schedule:work

# Chạy toàn bộ Feature Test tự động
php artisan test --compact

# Chạy riêng các test của Order API
php artisan test --compact tests/Feature/OrderApiTest.php
php artisan test --compact tests/Feature/OrderSeniorFeaturesTest.php
```
