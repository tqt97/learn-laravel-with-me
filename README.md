# Order Management API

Một Laravel API nhỏ nhưng được thiết kế như một bài tập production engineering: khi một khách hàng đặt order, hệ thống phải xác thực đúng người, giữ tồn kho an toàn, tính tiền chính xác, chống retry tạo trùng và vẫn truy vết được toàn bộ vòng đời đơn hàng.

## Vì sao project này đáng đọc?

Project không dừng ở CRUD:

- Sanctum login và ownership policy.
- Thin Controller → Form Request → DTO → OrderService → API Resource.
- Transaction và row lock để chống overselling.
- Pricing pipeline cho voucher, shipping fee và VAT.
- Integer minor units cho phép tính tiền; database lưu decimal.
- State machine: pending, paid, shipped, cancelled, returned.
- Persistent idempotency reservation cho request retry.
- Queue listeners cho email và audit history.
- Scheduler tự động cancel order quá hạn và hoàn kho.
- Pest feature tests bao phủ cả happy path lẫn failure path.

## Core business value

Đây là các rủi ro nghiệp vụ mà code chủ động bảo vệ:

- **Không bán vượt tồn kho:** transaction + row lock giữ cho kiểm tra và trừ kho là một hành động nguyên tử.
- **Không tạo trùng đơn khi retry:** persistent idempotency key xử lý double-click, timeout và client retry.
- **Không tính sai tiền:** pricing pipeline dùng integer minor units thay vì float.
- **Không cho đổi vòng đời tùy ý:** state machine, cancel reason và policy giới hạn hành động theo owner/trạng thái.
- **Không cho client tự xác nhận thanh toán/giao hàng:** public API chỉ nhận `cancelled`/`returned`; `paid`/`shipped` dành cho payment/fulfillment flow.
- **Không hoàn kho hai lần:** khóa order trước khi cancel/delete/return và khóa product theo thứ tự ổn định.
- **Có thể giải trình và phục hồi:** audit history, after-commit events, queue và command hủy đơn quá hạn.
- **Có thể vận hành:** rate limit, pagination cap, stable pagination, eager loading và feature tests cho failure path.

Muốn xem lộ trình giá trị từ CRUD đến concurrency/idempotency, đọc [bản đồ kiến thức và giá trị](docs/order_api_learning_values.md). Chi tiết triển khai nằm trong [full architecture guide](docs/laravel_order_architecture_guide.md).

Các lỗi bảo mật và edge case đã rà soát được tổng hợp trong [consolidated review checklist](docs/checklist_error.md).

## Architecture at a glance

    Client
      -> Sanctum + rate limit
      -> idempotency reservation
      -> Form Request + DTO
      -> OrderService transaction
           -> lock products
           -> reserve stock
           -> pricing pipeline
           -> persist order/items
           -> dispatch after commit
      -> OrderResource JSON

## Stack

- Laravel 13
- PHP 8.3+
- SQLite local; database driver có thể thay đổi cho deployment
- Laravel Sanctum 4
- Pest 5
- Laravel Pint
- Database queue/cache mặc định trong local checkout

## Start here

Full runbook nằm ở [docs/laravel_order_architecture_guide.md](docs/laravel_order_architecture_guide.md). README này chỉ giữ overview và đường dẫn bắt đầu.

Setup local:

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed
php artisan serve --host=127.0.0.1 --port=8000
```

Demo credentials:

```text
email: test@example.com
password: password
```

Lệnh migrate:fresh --seed sẽ xóa database local. Không dùng trên production.

## API flow

    POST /api/login
      -> nhận Sanctum Bearer token
    GET /api/user
      -> xác minh identity
    POST /api/orders
      -> tạo order với Authorization và Idempotency-Key
    GET/PATCH/DELETE /api/orders/{order_code}
      -> đọc, chuyển trạng thái hoặc soft-delete order của owner

Quick smoke test:

```bash
TOKEN='1|paste-the-real-token-here'

curl http://127.0.0.1:8000/api/user \
  -H "Accept: application/json" \
  -H "Authorization: Bearer $TOKEN"

curl -X POST http://127.0.0.1:8000/api/orders \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Idempotency-Key: order-test-001" \
  -d '{"shipping_address":"123 Nguyen Hue, TP.HCM","items":[{"product_id":1,"quantity":2}]}'
```

Muốn lấy token đầu tiên, xem phần login chi tiết trong [full guide](docs/laravel_order_architecture_guide.md).

## Quality bar

```bash
php artisan test --compact
vendor/bin/pint --dirty --format agent
```

Current feature coverage includes auth, validation, rate limiting, policy, pricing precision, stock race boundaries, state transitions, idempotency, queue listener dispatch, scheduled cancellation and audit history.

## Operations

Local queue worker:

```bash
php artisan queue:work database --sleep=3 --tries=3 --timeout=90
```

Local scheduler:

```bash
php artisan schedule:work
```

Deployment, environment variables, cron, worker lifecycle, troubleshooting và command catalog đều nằm trong [full guide](docs/laravel_order_architecture_guide.md).

## Repository map

    app/Http/Controllers/Api/     API endpoints
    app/Http/Requests/             validation
    app/DTOs/                      transport objects
    app/Services/                  order business logic
    app/Pipelines/Pricing/         pricing stages
    app/Models/                    Eloquent models
    app/Events/                    domain events
    app/Listeners/                 queued side effects
    app/Console/Commands/           scheduled order command
    database/migrations/           schema and idempotency storage
    tests/Feature/                 behavior contracts
    docs/                          architecture and operations guide

## Scope and production notes

Repository này chưa bao gồm Docker, CI/CD, web-server config hoặc Laravel Cloud configuration. Production cần tự xác minh mail transport, queue worker, scheduler, database concurrency, Redis nếu dùng và rollback strategy.
