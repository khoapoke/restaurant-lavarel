# 🛠️ TÀI LIỆU KỸ THUẬT DỰ ÁN (TECHNICAL DEVELOPER MANUAL)
# Backend Service: Restaurant Management & Online Food Ordering

> **Dành riêng cho Kỹ sư phần mềm, Backend Developers và Người đánh giá kỹ thuật (Technical Reviewers)**  
> **Kiến trúc:** Pure RESTful API | Modular Monolith (9 Modules + Core) | Layered Architecture (Controller - FormRequest - Service L3 - Model - Resource)  
> **Framework & Runtime:** Laravel 11.x | PHP 8.3 | MySQL 8.0+ | Redis 7.2 | Neo4j 5 | Meilisearch 1.7 | Google Gemini AI | Laravel Sanctum

---

## 📌 1. Tổng quan Kiến trúc Kỹ thuật (Architectural Overview)

Dự án này là phân hệ **Backend Service thuần RESTful API** phục vụ các Client bên ngoài (ReactJS, NextJS, VueJS hoặc Mobile Apps). Toàn bộ luồng dữ liệu được thiết kế theo hướng không phụ thuộc giao diện (zero Blade views / zero Web sessions).

### Các nguyên tắc thiết kế nòng cốt:
1. **Kiến trúc Modular Monolith (Module-based):**
   - Hệ thống được phân rã thành **9 Module nghiệp vụ độc lập** theo ranh giới Bounded Context: `Auth`, `Menu`, `Cart`, `Order`, `Reservation`, `Payment`, `Report`, `Recommendation`, `Chat` và hạ tầng `Core/Shared`.
   - Mỗi module tự đóng gói các thành phần chuyên biệt: `Controllers`, `Services` (tầng nghiệp vụ L3 chuyên sâu), `Models` (Eloquent ORM), `Requests` (xác thực dữ liệu FormRequest), và `Resources` (chuẩn hóa JSON đầu ra).
2. **Chuẩn hóa phản hồi tuyệt đối (Unified JSON Response Envelopes):**
   - Thành công: `{"success": true, "code": 200/201, "message": "...", "data": { ... }}`
   - Thất bại: `{"success": false, "code": 4xx/5xx, "message": "...", "errors": { ... }}`
   - Xem chi tiết tại: [be_docs/api_protocol_specification.md](be_docs/api_protocol_specification.md).
3. **Lá chắn Ngoại lệ Toàn cục (Global Exception Shielding):**
   - Middleware `ForceJsonResponse` tự động ép header `Accept: application/json` cho mọi request đến `/api/*`, triệt tiêu triệt để hành vi mặc định redirect về route HTML `login` của Laravel khi thiếu Bearer Token.
   - Bắt và đóng gói toàn bộ các exception (`ValidationException` 422, `AuthenticationException` 401, `AuthorizationException` 403, `ModelNotFoundException` 404, `HttpException` 409/429, `Throwable` 500) mà không làm lộ file stack trace ra ngoài.
4. **Hiệu năng cao với Redis In-Memory Caching & Distributed Locks:**
   - Sử dụng thư viện thuần PHP `predis/predis` (v3.7) kết nối với Redis Server (Docker port 6379), không yêu cầu cài extension C `php_redis.dll`.
   - Caching menu danh mục (`menu:categories:active`) và gợi ý món theo thời tiết (`weather_rec_*`).
   - Sử dụng `Cache::lock()` chống tình trạng Race Condition (đặt trùng bàn ăn `BKG-02` hoặc double-click checkout `ORD-01`).

---

## 🧰 2. Tech Stack & Infrastructure

| Thành phần | Công nghệ / Thư viện | Vai trò kỹ thuật |
| :--- | :--- | :--- |
| **Backend Framework** | Laravel 11.x | Core Framework, Routing, Container DI, Artisan CLI |
| **Language & Runtime**| PHP 8.3 (ZTS/NTS) | Type hint nghiêm ngặt, Backed Enums, Constructor Promotion, Attributes |
| **Primary Database** | MySQL 8.0+ / 8.4+ (InnoDB) | Lưu trữ quan hệ 14 bảng chính (gồm 12 bảng nghiệp vụ cốt lõi + 2 bảng Chat), hỗ trợ cột JSON mở rộng (`chat_di_ung`, `che_do_an`, `the_thoi_tiet`) |
| **In-Memory Cache & Lock** | Redis 7.2 (Alpine - Docker) | Caching dữ liệu đọc tần suất cao và xử lý Khóa phân tán (Distributed Lock) |
| **Graph Database** | Neo4j 5 Community (Bolt `7687`) | Gợi ý món bán kèm (Market Basket Analysis) và gợi ý cá nhân hóa (Collaborative Filtering) kèm fallback MySQL |
| **Search Engine** | Meilisearch 1.7 (`7700` + Laravel Scout) | Tìm kiếm thực đơn chịu lỗi chính tả (Typo-Tolerance) & tiếng Việt không dấu kèm fallback SQL `LIKE` |
| **AI Chatbot** | Google Gemini API (`gemini-3.5-flash-lite`) | Trợ lý ẩm thực thông minh kết hợp bàn giao nhân viên trực chat (Hybrid CS) |
| **Redis Client** | `predis/predis` ^3.7 | Driver PHP thuần kết nối Redis không cần cài đặt DLL |
| **Authentication** | Laravel Sanctum ^4.3 | Xác thực Stateless Bearer Token, quản lý phân quyền RBAC (`ADMIN`, `STAFF`, `CUSTOMER`) |
| **External Integrations**| OpenWeatherMap API & VietQR Napas 247 | Gợi ý thực đơn theo thời tiết & sinh mã VietQR chuyển khoản ngân hàng |
| **Testing** | PHPUnit 11 / Laravel Test | Bộ test tự động kiểm thử nghiệp vụ, kết nối Redis và API contract |

---

## 📂 3. Cấu trúc Thư mục Hệ thống (Project Structure)

```text
restaurant-lavarel/
├── app/
│   ├── Http/
│   │   └── Controllers/Controller.php  # Base Controller gốc của Laravel
│   ├── Modules/                        # KIẾN TRÚC MODULAR MONOLITH (9 MODULES + CORE)
│   │   ├── Core/                       # BaseController, ApiResponse, 11 Backed Enums, Middlewares
│   │   ├── Auth/                       # Account, UserProfile, Role, OTP Reset, Admin Accounts
│   │   ├── Menu/                       # Category, Dish (Meilisearch), Weather Recommendations (Redis Cache)
│   │   ├── Cart/                       # Cart, CartItem (BelongsToMany Pivot)
│   │   ├── Order/                      # Order, OrderItem, Dine-in QR Ordering & Kitchen Display System (KDS)
│   │   ├── Reservation/                # DiningTable, Reservation, Peak-hour Deposit (Redis Lock)
│   │   ├── Payment/                    # Payment, VietQR Napas 247, Manual Confirm, Reconcile, Refund, Webhook
│   │   ├── Report/                     # Dashboard & Analytics (Revenue, Orders, Top Dishes, Reservations)
│   │   ├── Recommendation/             # Neo4j Graph DB (Cross-sell, Personalized, Graph Stats)
│   │   └── Chat/                       # ChatSession, ChatMessage, Gemini AI Chatbot & Staff CSKH
│   └── Providers/
│       └── AppServiceProvider.php      # ServiceProvider cấu hình hệ thống & MorphMap
├── be_docs/                            # HỆ THỐNG TÀI LIỆU KỸ THUẬT (TECHNICAL DOCS)
│   ├── README.md                       # Trang mục lục điều hướng trung tâm
│   ├── system_conventions.md           # Quy ước hệ thống cốt lõi, 11 Backed Enums, Redis keys, Ports
│   ├── api_protocol_specification.md   # Chuẩn Response Envelopes, Mã lỗi HTTP, Headers & Axios
│   ├── modules/                        # Đặc tả Use Cases & Thuật toán L3 chi tiết cho 9 modules
│   │   └── auth.md, menu.md, cart.md, order.md, reservation.md, payment.md, report.md, recommendation.md, chat.md
│   ├── modules.md                      # Bản đồ 9 Modules & Danh sách API thực tế (103 endpoints + aliases)
│   ├── glossary_and_laravel_eloquent_mapping.md # Ánh xạ 14 Model Eloquent & Foreign Key Matrix
│   └── memory/
│       ├── architectural-decisions.md  # Nhật ký quyết định kiến trúc hệ thống (ADR-001 -> ADR-027)
│       └── lessons-learned.md          # Lưu vết bài học kinh nghiệm và giải pháp fix lỗi môi trường
├── database/
│   ├── migrations/                     # Schema 14 bảng MySQL + personal_access_tokens + password_reset_tokens
│   └── seeders/
│       └── RestaurantSeeder.php        # Bộ dữ liệu mẫu đầy đủ cho toàn bộ hệ thống
├── OVERVIEW.md                         # Tài liệu mô tả chức năng & giá trị dự án cho Khách hàng/Người dùng
└── routes/
    └── api.php                         # Aggregator nạp toàn bộ Route từ app/Modules/*/Routes/api.php
```

> 🎯 **Kiến trúc Pure Modular:** Toàn bộ hệ thống hoạt động 100% thuần theo 9 Module độc lập, giao tiếp chuẩn RESTful JSON qua `/api/v1/*`. Xem hướng dẫn chạy test tự động tại Mục 7 bên dưới.

---

## 🚀 4. Hướng dẫn Cài đặt & Khởi chạy (Developer Setup Guide)

### Bước 1: Yêu cầu môi trường
- **PHP** >= 8.3 (Khuyến nghị dùng PHP 8.3 trong Laragon trên Windows).
- **Composer** bản 2.x.
- **MySQL** 8.0+ (Chạy trên cổng `3306`).
- **Docker Desktop** (Dùng để chạy container Redis `redis-server` trên cổng `6379`).

> [!TIP]
> **Cấu hình PATH trên Windows (PowerShell):**
> Nếu lệnh `php` hoặc `composer` chưa nhận diện được trong Terminal, hãy cấu hình biến môi trường PATH:
> ```powershell
> $env:PATH = "C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64;C:\laragon\bin\composer;$env:PATH"
> ```

---

### Bước 2: Clone repository & Cài đặt dependencies
```bash
git clone <URL_REPO>
cd restaurant-lavarel
composer install
```

---

### Bước 3: Cấu hình biến môi trường `.env`
Sao chép file `.env.example` thành `.env`:
```powershell
copy .env.example .env
```

Kiểm tra và cập nhật các thông số nòng cốt trong file `.env`:
```dotenv
APP_NAME=RestaurantAPI
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

# 1. Cơ sở dữ liệu MySQL
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=restaurant_laravel
DB_USERNAME=root
DB_PASSWORD=

# 2. Redis Caching & Distributed Locks
CACHE_STORE=redis
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=null

# 3. Cấu hình VietQR Napas 247
VIETQR_BANK_BIN=970403
VIETQR_ACCOUNT_NO=060269723389
VIETQR_TEMPLATE=compact2
```

Tạo application key:
```bash
php artisan key:generate
```

---

### Bước 4: Khởi động Redis Container qua Docker
Kiểm tra và khởi động container Redis đã có sẵn:
```bash
docker start <ten_container_redis_cua_ban>
```
*(Nếu chưa có container `redis-server`, chạy lệnh tạo mới sau:)*
```bash
docker run -d --name redis-server -p 6379:6379 --restart unless-stopped redis:7.2-alpine
```

Kiểm tra kết nối Redis:
```bash
docker exec redis-server redis-cli ping
# Kết quả phản hồi: PONG
```

---

### Bước 5: Chạy Migration, Seeder & Làm mới đồng bộ 5 CSDL (MySQL, Redis, Meilisearch, Neo4j, MongoDB)
> [!NOTE]
> Lệnh `php artisan migrate:fresh --seed` **chỉ xóa và tạo lại các bảng trong MySQL** (`restaurant_laravel`), không tự làm mới 4 CSDL NoSQL chạy độc lập trong Docker. Khi cần làm sạch và đồng bộ lại toàn bộ dữ liệu trên cả 5 CSDL (khuyến nghị chạy qua container `restaurant-app` để dùng sẵn `ext-mongodb`), thực hiện lần lượt bộ lệnh sau:

1. **MySQL** *(xóa sạch, tạo lại 14 bảng và nạp dữ liệu mẫu)*:
   ```powershell
   docker compose exec app php artisan migrate:fresh --seed
   ```
2. **Redis** *(xóa sạch bộ nhớ đệm & khóa phân tán cũ)*:
   ```powershell
   docker compose exec app php artisan cache:clear
   ```
3. **Meilisearch** *(xóa chỉ mục cũ và nạp lại toàn bộ món ăn từ MySQL)*:
   ```powershell
   docker compose exec app php artisan scout:flush "App\Modules\Menu\Models\Dish"
   docker compose exec app php artisan scout:import "App\Modules\Menu\Models\Dish"
   docker compose exec app php artisan scout:sync-index-settings
   ```
4. **Neo4j** *(xóa trắng đồ thị cũ và đồng bộ lại `Category`, `Dish`, `Customer`, `Order` từ MySQL)*:
   ```powershell
   docker compose exec app php artisan neo4j:sync --fresh
   ```
5. **MongoDB** *(xóa trắng đánh giá cũ và seed lại mẫu khớp với ID món/tài khoản MySQL mới)*:
   ```powershell
   docker compose exec app php artisan mongodb:seed-reviews --fresh --with-flagged
   ```
   *(Bỏ cờ `--with-flagged` nếu chỉ muốn seed 8 đánh giá sạch, không kèm 2 bình luận vi phạm mẫu để demo bộ lọc tục tĩu).*

> [!WARNING]
> **Lưu ý khi đồng bộ Neo4j:** Trong `database/seeders/RestaurantSeeder.php`, nhóm dữ liệu giao dịch (`OrderSeeder`, `CartSeeder`, `ReservationSeeder`, `ChatSeeder`) có thể đang được comment tắt để giữ DB sạch. Nếu muốn Neo4j có sẵn lịch sử đơn hàng để demo gợi ý món gọi kèm và cá nhân hóa ngay sau khi chạy `migrate:fresh --seed`, hãy mở comment `OrderSeeder` (hoặc tạo một vài đơn hàng hoàn tất) trước khi chạy `neo4j:sync --fresh`.

---

### Bước 6: Khởi chạy API Development Server
```bash
php artisan serve
```
Server sẽ chạy tại địa chỉ: `http://127.0.0.1:8000` (Prefix API: `http://127.0.0.1:8000/api/v1/`).

---

## 🔑 5. Danh Sách Tài Khoản Kiểm Thử Mặc Định (Seed Credentials)

| STT | Username | Mật khẩu | Vai trò (`Role`) | Email | Trạng thái | Mục đích kiểm thử API |
| :---: | :--- | :---: | :--- | :--- | :---: | :--- |
| **1** | `admin` | `Password@123` | `ADMIN` | `admin@restaurant.com` | `ACTIVE` | Toàn quyền kiểm thử các API Quản trị (`/api/v1/admin/*`) |
| **2** | `admin1` | `123` | `ADMIN` | `admin@restaurant.com` | `ACTIVE` | Tài khoản admin phụ để test |
| **3** | `staff1` | `123` | `STAFF` | `staff1@restaurant.com` | `ACTIVE` | Kiểm thử nghiệp vụ Bếp, Phục vụ, Xếp bàn, Thu ngân |
| **4** | `kh1` | `123` | `CUSTOMER` | `khachhang1@gmail.com` | `ACTIVE` | Kiểm thử cơ chế **Auto-Upgrade BCrypt** trong lần login đầu tiên |
| **5** | `kh2` | `123` | `CUSTOMER` | `khachhang2@gmail.com` | `ACTIVE` | Kiểm thử Khách hàng đặt món, giỏ hàng, đặt bàn |
| **6** | `kh_locked` | `123` | `CUSTOMER` | `locked@gmail.com` | `LOCKED` | Kiểm thử middleware `account.active` chặn 403 Forbidden |
| **7** | `bian` | `123` | `CUSTOMER` | `anomyous41@gmail.com` | `ACTIVE` | tài khoản kiểm thử cho email |

---

## ⚡ 6. Cơ Chế Kỹ Thuật Chuyên Sâu (Deep Technical Implementations)

### 1. Redis Distributed Lock chống Race Condition
- **Đặt bàn ăn (`ReservationService::createReservation`):**  
  Bảo vệ tài nguyên bàn ăn bằng `Cache::lock("lock:reservation:table:{$tableId}", 5)`. Khóa tuần tự hóa trong 3 giây. Nếu có 2 request đặt cùng một bàn vào cùng khung giờ $\pm 119$ phút, request đến sau sẽ bị chặn lại hoặc nhận lỗi `409 Conflict`.
- **Tạo đơn hàng (`OrderService::checkout`):**  
  Bảo vệ phiên giỏ hàng bằng `Cache::lock("lock:order:checkout:{$accountId}", 10)`. Ngăn chặn hoàn toàn hiện tượng người dùng double-click nút thanh toán trên Web/App tạo ra 2 đơn hàng trùng lặp.

### 2. Tự động nâng cấp mật khẩu (Auto-Upgrade BCrypt)
- Khi gọi `POST /api/v1/auth/login`:
  - Nếu mật khẩu trong DB đã ở định dạng hash BCrypt (`$2y$`, `$2a$`, `$2b$`) $\rightarrow$ Dùng `Hash::check()`.
  - Nếu mật khẩu trong DB là chuỗi plaintext cũ (như `'123'`) $\rightarrow$ Sử dụng `hash_equals()` kiểm tra, nếu trùng khớp hệ thống lập tức băm `Hash::make()` và cập nhật đè xuống MySQL ngay tại thời điểm đăng nhập thành công.

### 3. Quy tắc toàn vẹn dữ liệu & Xóa mềm (Soft Delete Policy)
- Bảng `MON_AN` tuyệt đối **không được xóa vật lý** (`DELETE FROM MON_AN`) để tránh vi phạm khóa ngoại trong `CHI_TIET_DON_HANG`.
- Luôn sử dụng cờ `da_xoa = true` và `hien_thi = false`. Khi xóa mềm một danh mục, hệ thống tự động ẩn toàn bộ món ăn thuộc danh mục đó.

---

## 🧪 7. Kiểm Thử Tự Động (Automated Testing)

Chạy bộ test suite của toàn bộ hệ thống:
```bash
php artisan test
```

Kiểm tra cấu hình và kết nối Redis từ Laravel:
```bash
php artisan tinker --execute="echo Illuminate\Support\Facades\Redis::ping() ? 'Redis OK' : 'Redis Fail';"
```

---

## 📚 8. Bản Đồ Tài Liệu Kỹ Thuật Chi Tiết (Technical Documentation Map)

1. **[Mục Lục Tài Liệu Trung Tâm](be_docs/README.md):** Bản đồ điều hướng tài liệu toàn hệ thống.
2. **[Đặc tả Mã Lỗi & Response Envelopes](be_docs/api_protocol_specification.md):** Cấu trúc JSON chuẩn, HTTP status codes, mã lỗi nghiệp vụ, hướng dẫn header từ Client.
3. **[Đặc Tả Nghiệp Vụ Từng Module (Use Cases)](be_docs/modules/):** Đặc tả chi tiết 9 Modules (103 API endpoints chính + aliases), FSM đơn hàng/bếp/đặt bàn, Redis Lock, Neo4j và Hybrid AI Chat.
4. **[Bản Đồ Module & Tiến Độ Dự Án](be_docs/modules.md):** Danh mục 9 Modules, phân rã danh sách API thực tế và trạng thái triển khai.
5. **[Đặc Tả Cơ Sở Dữ Liệu & Eloquent Mapping](be_docs/glossary_and_laravel_eloquent_mapping.md):** 14 Models Eloquent, bảng quan hệ nhiều - nhiều, 11 Backed Enums, cách xử lý 6 bẫy lỗi mapping DB.
6. **[Nhật Ký Quyết Định Kiến Trúc (ADRs)](be_docs/memory/architectural-decisions.md):** Toàn bộ lịch sử quyết định kiến trúc từ ADR-001 đến ADR-027.
7. **[Bài Học Kinh Nghiệm (Lessons Learned)](be_docs/memory/lessons-learned.md):** Sổ tay xử lý sự cố môi trường và cạm bẫy kỹ thuật.
