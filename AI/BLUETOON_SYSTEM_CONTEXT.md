# BLUETOON — BẢN ĐẶC TẢ NGỮ CẢNH HỆ THỐNG & AUDIT THIẾT KẾ TOÀN DIỆN
## (BLUETOON SYSTEM CONTEXT & DESIGN SYSTEM AUDIT)

> **Mục đích tài liệu:** Tài liệu này phản ánh **CHÍNH XÁC 100% hiện trạng source code** đang vận hành của hệ thống ComicAI (thương hiệu người dùng: **BlueToon**). Tài liệu được sử dụng làm nguồn sự thật (Single Source of Truth) để cung cấp bối cảnh toàn diện cho các kỹ sư và Agent AI trong các phiên làm việc tiếp theo, ngăn chặn tuyệt đối tình trạng suy diễn, sai lệch Design System, hiển thị sai quy tắc tiền tệ/Coin hoặc phá vỡ cấu trúc nghiệp vụ tài chính.
> 
> **Ngày lập báo cáo:** 30/11/2026  
> **Nguyên tắc phân loại bằng chứng:**
> - **[ĐÃ XÁC MINH]:** Có bằng chứng trực tiếp trong source code (kèm đường dẫn file, tên hàm/component, số dòng).
> - **[SUY LUẬN]:** Có dấu hiệu trong code nhưng chưa đủ bằng chứng kết luận là chuẩn chung.
> - **[CHƯA XÁC ĐỊNH]:** Tính năng chưa tồn tại hoặc không tìm thấy trong source code.

---

## MỤC LỤC
1. [Tổng quan hệ thống](#1-tổng-quan-hệ-thống)
2. [Kiến trúc Backend](#2-kiến-trúc-backend)
3. [Kiến trúc Frontend](#3-kiến-trúc-frontend)
4. [Database & Quan hệ dữ liệu](#4-database--quan-hệ-dữ-liệu)
5. [Các module nghiệp vụ chi tiết](#5-các-module-nghiệp-vụ-chi-tiết)
6. [Luồng tài chính & Sổ cái kế toán](#6-luồng-tài-chính--sổ-cái-kế-toán)
7. [Quy tắc Coin](#7-quy-tắc-coin)
8. [Quy tắc VND & Formatter tiền tệ](#8-quy-tắc-vnd--formatter-tiền-tệ)
9. [Quy tắc các loại số dư](#9-quy-tắc-các-loại-số-dư)
10. [Design System tổng thể](#10-design-system-tổng-thể)
11. [Bảng màu chính thức](#11-bảng-màu-chính-thức)
12. [Typography & Font chữ](#12-typography--font-chữ)
13. [Layout, Container & Background](#13-layout-container--background)
14. [Danh mục Component dùng chung](#14-danh-mục-component-dùng-chung)
15. [Quy tắc Responsive](#15-quy-tắc-responsive)
16. [Quy tắc bắt buộc khi phát triển tính năng mới](#16-quy-tắc-bắt-buộc-khi-phát-triển-tính-năng-mới)
17. [Các điểm sai lệch, lỗi & không đồng nhất đã phát hiện](#17-các-điểm-sai-lệch-lỗi--không-đồng-nhất-đã-phát-hiện)
18. [Danh mục file cốt lõi & Đường dẫn](#18-danh-mục-file-cốt-lõi--đường-dẫn)
19. [Những phần chưa xác định / Chưa triển khai](#19-những-phần-chưa-xác-định--chưa-triển-khai)

---

## 1. TỔNG QUAN HỆ THỐNG

- **Tên dự án:** ComicAI — Nền tảng đọc truyện tranh trực tuyến tích hợp trí tuệ nhân tạo. **[ĐÃ XÁC MINH: `package.json`, `AI/PROJECT.md`]**
- **Thương hiệu hiển thị người dùng (Brand Name):** **BlueToon** (Website title: *"BlueToon — Nền tảng đọc truyện tranh trực tuyến"*). **[ĐÃ XÁC MINH: `frontend/src/router/index.ts:67`]**
- **Mô hình kiến trúc:** Decoupled SPA (Single Page Application) + Headless RESTful API:
  - **Backend API:** Laravel Framework kết nối MySQL CSDL và SQLite (test suite).
  - **Frontend SPA:** Vue 3 + TypeScript + Vite + Pinia Store + Custom CSS Design Tokens (Không sử dụng Tailwind CSS framework).
  - **Broadcasting / Realtime:** Laravel Reverb WebSocket Server + Laravel Echo + Pusher JS Client.
  - **Lưu trữ tệp:** Local storage link (`public/storage` symlink tới `storage/app/public`).
- **Phân hệ người dùng:**
  1. **Độc giả (Reader):** Đọc truyện, theo dõi, lưu tủ sách, đánh giá 5 sao, bình luận, nạp Coin, mua truyện VIP, tham gia cộng đồng, nhắn tin trực tiếp.
  2. **Tác giả (Creator):** Quản lý tác phẩm (Studio), đăng truyện, tạo chương, tải ảnh webtoon, gửi duyệt chương, xem báo cáo doanh thu & nợ tác giả.
  3. **Quản trị viên (Admin):** Kiểm duyệt truyện/chương, duyệt đơn đăng ký Creator, quản lý người dùng, duyệt đơn nạp Coin ngân hàng, xử lý hoàn tiền VIP, cấu hình hệ thống, phát thông báo broadcast, xử lý báo cáo vi phạm.

---

## 2. KIẾN TRÚC BACKEND

### 2.1 Phiên bản & Môi trường thực tế
- **Laravel Framework:** `13.38.0` **[ĐÃ XÁC MINH: lệnh `php artisan --version`]**
- **PHP Runtime:** `^8.3` (Hỗ trợ typed properties, match expressions, constructor promotion) **[ĐÃ XÁC MINH: `backend/composer.json:9`]**
- **Broadcasting Engine:** `laravel/reverb: ^1.14` **[ĐÃ XÁC MINH: `backend/composer.json:11`]**
- **Authentication:** `laravel/sanctum: ^4.3` **[ĐÃ XÁC MINH: `backend/composer.json:12`]**
- **Test Framework:** `phpunit/phpunit: ^12.5.12` **[ĐÃ XÁC MINH: `backend/composer.json:21`]**

### 2.2 Cấu trúc thư mục Backend
```text
backend/
├── app/
│   ├── Events/                 # Realtime Broadcast Events (CoinPaymentApproved, MessageSent, etc.)
│   ├── Exceptions/               # Custom Domain Exceptions (InsufficientCoinsException, etc.)
│   ├── Http/
│   │   ├── Controllers/Api/     # 37 RESTful API Controllers
│   │   ├── Middleware/          # EnsureGuestApi, EnsureRole, EnsureUserIsActive
│   │   ├── Requests/            # Form Requests validation
│   │   └── Resources/           # API JSON Resources (ChapterReaderResource, etc.)
│   ├── Mail/                    # Mailable classes (CoinPaymentConfirmedUserMail, etc.)
│   ├── Models/                  # 38 Eloquent Models
│   ├── Notifications/           # 26 Database & Realtime Notifications
│   ├── Policies/                # Authorization Policies (ChapterPolicy, ComicPolicy)
│   ├── Providers/               # AppServiceProvider
│   └── Services/                # Business logic layer (WalletService, ComicPurchaseService, etc.)
│       └── Contracts/           # Service Interfaces (WalletServiceInterface, etc.)
├── bootstrap/app.php            # Middleware pipeline & custom error handler (ERR-XXXXXXXX)
├── config/                      # coin.php, vip.php, auth.php, broadcasting.php, etc.
├── database/
│   ├── migrations/              # 46 Database migrations
│   └── seeders/                 # Database seeders
└── routes/
    ├── api.php                  # API Endpoints
    └── channels.php             # Realtime Broadcast channel authorizations
```

### 2.3 Authentication & Authorization
- **Cơ chế xác thực:** Laravel Sanctum Token/Session Stateful API (`$middleware->statefulApi()` trong `bootstrap/app.php:28`). **[ĐÃ XÁC MINH]**
- **Middleware cốt lõi:**
  - `auth:sanctum`: Bắt buộc đăng nhập.
  - `active` (`EnsureUserIsActive`): Chặn tài khoản có `is_active = false` (bị khóa bởi Admin). **[ĐÃ XÁC MINH: `backend/app/Http/Middleware/EnsureUserIsActive.php`]**
  - `role:{role}` (`EnsureRole`): Kiểm tra quyền (`reader`, `creator`, `admin`). **[ĐÃ XÁC MINH: `backend/app/Http/Middleware/EnsureRole.php`]**
  - `guest.api` (`EnsureGuestApi`): Chặn người dùng đã đăng nhập vào route khách (login/register). **[ĐÃ XÁC MINH: `backend/app/Http/Middleware/EnsureGuestApi.php`]**
  - `throttle:{requests},{minutes}`: Rate limiting bảo vệ API chống spam (comment, chat, login, thanh toán).

### 2.4 Quản lý giao dịch tài chính, Transaction & Locking
- **Database Transactions:** 100% các thao tác thay đổi số dư, mua truyện, hoàn tiền, nạp Coin đều bọc trong `DB::transaction(function() { ... })`. **[ĐÃ XÁC MINH: `WalletService.php`, `ComicPurchaseService.php`, `ComicRefundService.php`]**
- **Pessimistic Locking (`lockForUpdate()`):** Khóa bản ghi `wallets` và `comic_purchases` để chống race condition.
- **Deterministic Lock Ordering (Chống Deadlock):** Khi giao dịch có nhiều tài khoản (ví dụ Reader và Creator), hệ thống luôn sắp xếp ID người dùng theo thứ tự tăng dần trước khi gọi `lockForUpdate()`:
  ```php
  // ComicPurchaseService.php:126-127 & ComicRefundService.php:100-101
  $lockIds = [$readerId, $creatorId];
  sort($lockIds);
  foreach ($lockIds as $uid) {
      $w = Wallet::where('user_id', $uid)->lockForUpdate()->first();
  }
  ```
- **Idempotency Mechanism:**
  - Client gửi header `X-Idempotency-Key` hoặc `idempotency_key` (UUID v4).
  - Backend lưu `idempotency_key` và mã hash SHA256 của payload (`payload_hash`) vào bảng `coin_transactions` hoặc `comic_refunds`.
  - Nếu key trùng nhưng payload khác -> ném `IdempotencyPayloadMismatchException` (HTTP 422).
  - Nếu key trùng và payload khớp -> trả về kết quả thành công trước đó mà không trừ Coin lần 2. **[ĐÃ XÁC MINH: `ComicPurchaseService.php:144-170`]**

### 2.5 Realtime Broadcasting & Thông báo
- **Broadcasting Engine:** Laravel Reverb (`reverb`).
- **Kênh phát thanh (`backend/routes/channels.php`):**
  - `chat.user.{userId}`: Private channel gửi thông báo cá nhân (`NotificationCreated`, `CoinPaymentApproved`).
  - `chat.conversation.{conversationId}`: Private channel gửi tin nhắn (`MessageSent`, `MessagesRead`).
  - `chat.online` / `online`: Presence channel theo dõi trạng thái trực tuyến của người dùng.
  - `admin.coin-payments`: Private channel dành riêng cho Admin nhận sự kiện đơn nạp Coin mới (`CoinPaymentSubmitted`).
- **Xử lý sự kiện thông báo sau Transaction (`DB::afterCommit`):**
  - Thông báo và Email CHỈ được phát sau khi Database Transaction đã commit thành công (`DB::afterCommit(...)`), ngăn chặn tình trạng gửi email/notification khi database bị rollback. **[ĐÃ XÁC MINH: `ComicPurchaseService.php:317`, `ComicRefundService.php:291`, `CoinPaymentService.php:299`]**

---

## 3. KIẾN TRÚC FRONTEND

### 3.1 Phiên bản & Công nghệ cốt lõi
- **Vue Runtime:** `3.5.44` (Composition API `<script setup lang="ts">`) **[ĐÃ XÁC MINH: `frontend/package.json:32`]**
- **Vue Router:** `5.4.0` (HTML5 History Mode `createWebHistory`) **[ĐÃ XÁC MINH: `frontend/package.json:33`]**
- **State Management:** `pinia: ^4.1.0` **[ĐÃ XÁC MINH: `frontend/package.json:30`]**
- **HTTP Client:** `axios: ^1.21.0` với cấu hình tập trung tại `frontend/src/services/httpClient.ts` **[ĐÃ XÁC MINH: `frontend/package.json:28`]**
- **Realtime Client:** `laravel-echo: ^2.6.3` kết hợp `pusher-js: ^8.6.0` **[ĐÃ XÁC MINH: `frontend/package.json:29, 31`]**
- **Build Tool:** `vite: ^8.3.4` + `vue-tsc: ^3.3.13` **[ĐÃ XÁC MINH: `frontend/package.json:41-42`]**
- **Tailwind CSS:** **HOÀN TOÀN KHÔNG SỬ DỤNG** (Không có trong dependencies/devDependencies, không có file config `tailwind.config.js`). Toàn bộ hệ thống sử dụng CSS thuần với Custom Properties. **[ĐÃ XÁC MINH: `frontend/package.json`]**

### 3.2 Cấu trúc thư mục Frontend
```text
frontend/src/
├── assets/             # Logo, icon tĩnh (logo.png)
├── components/         # Các component Vue tái sử dụng
│   ├── admin/          # Component dành riêng cho Admin (Modals, DiffViewers)
│   ├── chat/           # Component chat realtime (MessageList, ConversationSidebar)
│   ├── comic/          # Component đánh giá sao truyện (ComicRatingWidget)
│   ├── common/         # Component dùng chung (StatusBadge, ConfirmModal, ComicPurchaseModal, etc.)
│   ├── community/      # Component cộng đồng (CommentSection, PostCard, Sidebars)
│   └── wallet/         # Component ví & thanh toán (BankQrPaymentModal, PaymentPolicyModal)
├── composables/        # Vue Composables (useChatEcho, useNotificationRealtime, useAdminSidebarScroll)
├── layouts/            # 3 Layout chính: DefaultLayout.vue, AdminLayout.vue, CreatorLayout.vue
├── pages/              # Các trang chính của ứng dụng
│   ├── admin/          # 15 trang quản trị Admin
│   ├── creator/        # 5 trang sáng tác Creator Studio
│   └── ...             # Các trang người dùng (HomePage, ComicDetailPage, WalletPage, etc.)
├── router/             # Cấu hình routes và navigation guards (index.ts)
├── services/           # Service gọi API Axios (adminService, catalogService, walletService, etc.)
├── stores/             # Pinia stores (auth, chat, communityFeed, notification, wallet, app)
├── styles/             # tokens.css, base.css, main.css
├── types/              # TypeScript interfaces và types
├── utils/              # Tiện ích bổ trợ (chapter.ts, genreUtils.ts, tagUtils.ts)
└── views/              # [Bất thường] Chứa CommunityPage.vue và PostDetailPage.vue
```

### 3.3 Layouts hệ thống
1. **`DefaultLayout.vue` (`frontend/src/layouts/DefaultLayout.vue`):**
   - Áp dụng cho toàn bộ các trang người dùng công khai.
   - Cấu trúc: `<AppHeader />` -> `<main class="layout-main"><slot /></main>` -> `<AppFooter />`.
   - Nền: `var(--color-bg)` (`#0b0f19`).
2. **`AdminLayout.vue` (`frontend/src/layouts/AdminLayout.vue`):**
   - Áp dụng cho các route `/admin/*`.
   - Cấu trúc: Fixed Sidebar trái (260px) + Topbar quản trị + Main content.
   - Nền tổng thể: `var(--color-bg-base)` *(xem cảnh báo Section 17)*. Sidebar: `var(--color-bg-surface)` (`#111827`).
   - Điểm nhận diện: Sử dụng màu **Amber/Gold** (`#fbbf24`, `#f59e0b`) cho active menu và badge thương hiệu Admin.
3. **`CreatorLayout.vue` (`frontend/src/layouts/CreatorLayout.vue`):**
   - Áp dụng cho các route `/creator/*`.
   - Cấu trúc: Studio Sidebar trái (260px) + Topbar Studio + Main content.
   - Nền tổng thể: `var(--color-bg)` (`#0b0f19`).
   - Điểm nhận diện: Sử dụng màu **Pastel Blue** (`#38bdf8`) của BlueToon cho active menu.

### 3.4 Quản lý trạng thái (Pinia Stores)
- `useAuthStore`: Quản lý session, profile người dùng, vai trò (`role`), token Sanctum, trạng thái xác thực.
- `useWalletStore`: Quản lý số dư Coin (`balance`), định dạng số dư (`formattedBalance`), danh sách gói nạp, sổ cái giao dịch của user.
- `useNotificationStore`: Quản lý danh sách thông báo, số lượng chưa đọc (`unreadCount`), đánh dấu đã đọc.
- `useChatStore`: Quản lý danh sách cuộc trò chuyện, tin nhắn active, tin nhắn chờ, unread count.
- `useCommunityFeedStore`: Bộ nhớ đệm bảng tin bài viết, khôi phục vị trí cuộn khi xem chi tiết rồi quay lại.

---

## 4. DATABASE & QUAN HỆ DỮ LIỆU

Hệ thống hiện tại gồm **34 bảng nghiệp vụ chính** (không tính 3 bảng mặc định của Laravel `migrations`, `cache`, `jobs`):

### 4.1 Danh mục & Nội dung Truyện
- `comics`: Bảng truyện tranh trung tâm. Khóa ngoại `user_id` liên kết `users.id` (Creator sở hữu). Chứa: `is_vip` (boolean), `price` (giá Coin mua truyện), `views_count`, `follows_count`, `rating_average`, `approval_status` (`draft`, `pending`, `approved`, `rejected`), `pending_changes` (JSON staged changes).
- `chapters`: Chương truyện. Khóa ngoại `comic_id` liên kết `comics.id`. Chứa: `chapter_number` (integer), `is_vip` (boolean), `price` (giá mở khóa chương lẻ), `status` (`draft`, `pending`, `published`, `rejected`).
- `chapter_images`: Ảnh trang webtoon cuộn dọc. Khóa ngoại `chapter_id`. Chứa `page_number`, `image_path`.
- `genres` & `comic_genre`: Thể loại truyện (cố định do Admin quản lý). Bảng trung gian nhiều-nhiều.
- `tags` & `comic_tag`: Nhãn nội dung (hỗ trợ tác giả tạo tag mới). Bảng trung gian nhiều-nhiều.
- `banners`: Banner slider trang chủ. Liên kết `comic_id`, `position`, `is_active`.
- `comic_ratings`: Đánh giá 5 sao. `UNIQUE(comic_id, user_id)`. Điểm `1 - 5`.

### 4.2 Thư viện & Tương tác người dùng
- `follows`: Độc giả theo dõi truyện tranh. `UNIQUE(user_id, comic_id)`.
- `bookmarks`: Độc giả lưu truyện vào tủ sách. `UNIQUE(user_id, comic_id)`.
- `reading_histories`: Vị trí đọc chương gần nhất. `UNIQUE(user_id, comic_id)`.
- `user_follows`: Độc giả theo dõi lẫn nhau. `UNIQUE(follower_id, following_id)`.

### 4.3 Cộng đồng (Community)
- `posts`: Bài viết bảng tin. Khóa ngoại `user_id`, `comic_id` (tùy chọn đính kèm truyện), `likes_count`, `comments_count`.
- `comments`: Bình luận đa tầng (hỗ trợ bình luận cho Post, Comic hoặc Chapter). Khóa ngoại `parent_id` (tự tham chiếu replies), `user_id`.
- `likes`: Lượt thích cho Post hoặc Comment. Polymorphic relation (`likeable_type`, `likeable_id`).
- `reports`: Báo cáo vi phạm nội dung (Post, Comment, Comic, Chapter).

### 4.4 Tin nhắn Realtime (Chat)
- `conversations`: Cuộc trò chuyện giữa 2 người dùng. Chứa `status` (`pending`, `accepted`, `rejected`), `initiator_id`.
- `conversation_participants`: Bảng trung gian người tham gia (`conversation_id`, `user_id`, `last_read_message_id`).
- `messages`: Tin nhắn văn bản. Hỗ trợ đính kèm ảnh (`attachments` JSON) và truyện (`comic_id`).

### 4.5 Phân hệ Creator Studio
- `creator_profiles`: Hồ sơ tác giả (`user_id`, `pen_name`, `bio`, `contact_email`, `status`).
- `creator_applications`: Hồ sơ độc giả nộp đơn đăng ký làm tác giả (`user_id`, `pen_name`, `sample_work_url`, `status`).
- `creator_application_histories`: Lịch sử các lần nộp đơn của user.
- `creator_audit_logs`: Nhật ký kiểm duyệt của Admin đối với Creator.
- `pen_name_reservations` & `pen_name_histories`: Quản lý tính duy nhất và lịch sử đổi bút danh.

### 4.6 Phân hệ Tài chính, Ví Coin, Sổ cái & Doanh thu
- `wallets`: Ví Coin của người dùng. `UNIQUE(user_id)`.
  - `balance`: Số dư Coin khả dụng hiện tại (unsigned integer, mặc định `0`).
  - `debt_balance`: Số dư nợ của Creator phát sinh do hoàn tiền (unsigned integer, mặc định `0`).
- `coin_transactions`: **Sổ cái bất biến (Append-only Ledger)** ghi nhận mọi biến động Coin.
  - Các cột: `wallet_id`, `user_id`, `type`, `amount`, `balance_before`, `balance_after`, `reference_type`, `reference_id`, `refund_for_transaction_id`, `idempotency_key`, `payload_hash`, `description`, `created_at`.
- `chapter_unlocks`: Bản ghi mở khóa chương lẻ (Mô hình cũ / Tương thích ngược).
- `comic_purchases`: Bản ghi mua trọn bộ truyện VIP.
  - Các cột: `user_id`, `comic_id`, `transaction_id`, `status` (`active`, `refunded`, `revoked`), `price_paid`, `purchase_count`, `purchased_at`, `revoked_at`, `refund_transaction_id`.
- `comic_revenue_distributions`: Phân bổ doanh thu tác giả và nền tảng.
  - Các cột: `purchase_id`, `comic_id`, `reader_id`, `creator_id`, `gross_amount`, `creator_share_rate` (basis points, mặc định 7000 = 70%), `creator_amount`, `platform_amount`, `creator_transaction_id`, `status` (`settled`, `refunded`).
- `comic_refunds`: Lịch sử kiểm toán hoàn tiền VIP của Admin.
  - Các cột: `purchase_id`, `comic_id`, `reader_id`, `creator_id`, `admin_id`, `gross_refund_amount`, `creator_reversal_amount`, `creator_clawback_amount`, `creator_debt_created`, `platform_reversal_amount`, `reason`, `status` (`completed`), `idempotency_key`, `reader_transaction_id`, `creator_transaction_id`.
- `creator_debt_ledgers`: Sổ cái nợ tác giả.
  - Các cột: `creator_id`, `refund_id`, `type` (`debt_incurred`, `debt_recovered`), `amount`, `debt_before`, `debt_after`, `reference_type`, `reference_id`, `description`, `created_at`.
- `platform_revenue_ledgers`: Sổ cái đảo doanh thu nền tảng khi hoàn tiền.
  - Các cột: `transaction_type` (`platform_reversal`), `amount`, `purchase_id`, `distribution_id`, `refund_id`, `comic_id`, `reader_id`, `creator_id`, `admin_id`, `status` (`completed`), `idempotency_key`, `description`, `recorded_at`.
- `coin_payment_settings`: Cấu hình tài khoản ngân hàng nhận tiền nạp Coin (Ngân hàng, số tài khoản, tên chủ thẻ, mã BIN, VietQR, thời hạn QR, chính sách thanh toán).
- `coin_payment_orders`: Đơn hàng nạp Coin chuyển khoản ngân hàng qua mã VietQR.
  - Các cột: `user_id`, `order_code` (unique, 8 ký tự `BTxxxxxx`), `package_id`, `coin_amount`, `payment_amount` (VNĐ), `bank_code`, `bank_bin`, `bank_account_number`, `bank_account_name`, `transfer_content`, `status` (`pending`, `awaiting_verification`, `paid`, `expired`, `cancelled`, `rejected`), `qr_url`, `policy_version`, `expires_at`, `paid_at`, `verified_by`, `bank_reference`, `rejection_reason`.
- `coin_payment_audits`: Lịch sử thao tác của Admin/Hệ thống trên đơn nạp Coin.
- `system_settings`: Bảng cấu hình hệ thống linh hoạt (`key` unique, `value`, `type`, `description`). Quản lý cấu hình thưởng chào mừng (`welcome_bonus_amount`, `welcome_bonus_enabled`).

---

## 5. CÁC MODULE NGHIỆP VỤ CHI TIẾT

| STT | Module nghiệp vụ | Trạng thái kỹ thuật | Model liên quan | Service / Controller chính | Mô tả chức năng & Quy tắc bất biến |
|:---:|---|:---:|---|---|---|
| 1 | **Đăng ký, Đăng nhập & Xác thực** | **ĐÃ TRIỂN KHAI** | `User`, `Wallet` | `AuthController`, `WalletService` | Xác thực Sanctum. Tự động khởi tạo ví Coin kèm thưởng chào mừng 50 Coin (nếu bật cấu hình). Hỗ trợ xác thực email qua link signed. |
| 2 | **Quản lý Tài khoản & Hồ sơ** | **ĐÃ TRIỂN KHAI** | `User` | `AccountProfileController`, `UserProfileController` | Xem/sửa thông tin, upload/xóa avatar, đổi mật khẩu. Xem hồ sơ công khai của độc giả và tác giả. |
| 3 | **Quản lý Truyện (Catalog & Studio)** | **ĐÃ TRIỂN KHAI** | `Comic`, `Genre`, `Tag` | `CreatorComicController`, `AdminComicCatalogController` | Creator tạo truyện (`draft` -> `pending` -> `approved`). Khi sửa truyện đã duyệt, lưu vào `pending_changes` chờ Admin duyệt lại. Hỗ trợ tối đa 3 thể loại và 10 tag. |
| 4 | **Quản lý Chương truyện (Chapters)** | **ĐÃ TRIỂN KHAI** | `Chapter`, `ChapterImage` | `CreatorChapterController`, `AdminChapterCatalogController` | Số chương là số nguyên tự động tăng (`next-number`). Tải ảnh webtoon, sắp xếp lại thứ tự, gửi duyệt đơn lẻ hoặc gửi duyệt hàng loạt. |
| 5 | **Đọc truyện (Reader Experience)** | **ĐÃ TRIỂN KHAI** | `Chapter`, `ReadingHistory` | `ChapterController`, `ReadingHistoryController` | Đọc cuộn dọc liên tục. Lưu vị trí chương đọc gần nhất (1 bản ghi/truyện). Chuyển chương bằng bàn phím (← / →). Hỗ trợ route chuyển hướng tương thích ngược `/comics/:slug/read/:chapterId`. |
| 6 | **Tìm kiếm truyện (Dual Search & AI)** | **ĐÃ TRIỂN KHAI** | `Comic` | `AiSearchController`, `AiSearchService`, `FallbackSearchService` | Hai chế độ: Tìm kiếm thường (Fulltext MySQL/LIKE) và Tìm kiếm AI (Gemini Semantic Retrieval kết hợp từ khóa Hybrid). Hiển thị badge độ phù hợp AI (🎯 Clue, ✨ Semantic, ✨ Hybrid). |
| 7 | **Đánh giá 5 sao & Bình luận** | **ĐÃ TRIỂN KHAI** | `ComicRating`, `Comment` | `ComicRatingController`, `CommentController` | Đánh giá truyện từ 1-5 sao kèm tính điểm trung bình thực tế. Bình luận đa tầng hỗ trợ like, reply, gắn tag "Tác giả" theo ngữ cảnh truyện. Tự động cuộn và highlight bình luận khi bấm từ thông báo. |
| 8 | **Ví Coin (Coin Wallet)** | **ĐÃ TRIỂN KHAI** | `Wallet`, `CoinTransaction` | `WalletController`, `WalletService` | Xem số dư Coin khả dụng, xem lịch sử giao dịch phân trang. Đã loại bỏ hoàn toàn tính năng nhận Coin miễn phí hàng ngày (Faucet discontinued - HTTP 410). |
| 9 | **Nạp Coin Chuyển khoản QR (VietQR)** | **ĐÃ TRIỂN KHAI** | `CoinPaymentOrder`, `CoinPaymentSetting` | `CoinPaymentOrderController`, `CoinPaymentService` | Chọn 6 gói nạp cố định (10k - 450k). Bắt buộc đọc & đồng ý chính sách thanh toán 7 điều khoản. Sinh mã đơn `BTxxxxxx` và nội dung chuyển khoản tự động. Sinh mã VietQR động chuẩn EMVCo có đếm ngược 15 phút. Nút "Tôi đã chuyển khoản" chuyển trạng thái sang `awaiting_verification` và bắn thông báo cho Admin. |
| 10 | **Mua truyện VIP bằng Coin** | **ĐÃ TRIỂN KHAI** | `ComicPurchase`, `CoinTransaction` | `ComicPurchaseController`, `ComicPurchaseService` | Áp dụng mô hình **COMIC_PURCHASE_ONLY** (mua trọn bộ truyện vĩnh viễn, mở khóa mọi chương hiện tại và chương tương lai). Không cho phép tác giả tự mua truyện của mình. Trừ Coin độc giả, phân bổ 70% Creator / 30% Platform. Tự động trừ nợ Creator nếu có nợ cũ. |
| 11 | **Hoàn tiền VIP (Admin Refund)** | **ĐÃ TRIỂN KHAI** | `ComicRefund`, `CreatorDebtLedger`, `PlatformRevenueLedger` | `AdminWalletLedgerController`, `ComicRefundService` | Thu hồi quyền đọc VIP của độc giả, hoàn trả 100% Coin vào ví độc giả. Thu hồi doanh thu Creator: nếu số dư ví không đủ, trừ sạch ví và ghi nhận phần thiếu vào Sổ nợ `CreatorDebtLedger`. Đảo doanh thu nền tảng vào `PlatformRevenueLedger`. Hỗ trợ mua lại truyện sau hoàn tiền. |
| 12 | **Kênh sáng tác (Creator Studio)** | **ĐÃ TRIỂN KHAI** | `CreatorProfile`, `CreatorApplication` | `CreatorProfileController`, `CreatorApplicationController` | Độc giả nộp đơn đăng ký kèm link tác phẩm mẫu. Admin duyệt/từ chối kèm lý do. Creator được cấp quyền truy cập studio quản lý tác phẩm và theo dõi thu nhập. |
| 13 | **Doanh thu Tác giả (Creator Earnings)** | **ĐÃ TRIỂN KHAI** | `ComicRevenueDistribution`, `CreatorDebtLedger` | `CreatorEarningsController`, `CreatorEarningsService` | Bảng điều khiển thu nhập tác giả: Doanh thu gộp (Coin), Doanh thu đã thu hồi (Coin), Doanh thu thực nhận ròng (Coin), Số dư nợ hiện tại (Coin), và Coin khả dụng trong ví. |
| 14 | **Rút tiền Tác giả (Creator Withdrawal)** | **CHƯA TỒN TẠI** | — | — | **CHƯA TRIỂN KHAI TRONG SOURCE CODE.** Doanh thu Creator hiện tại được cộng trực tiếp dưới dạng Coin vào ví người dùng (`wallets.balance`). Không có bảng, model, controller hay API rút tiền về tài khoản ngân hàng nào. |
| 15 | **Quản trị Hệ thống (Admin Hub)** | **ĐÃ TRIỂN KHAI** | Các Model Admin | `AdminDashboardController`, `AdminWalletLedgerController`, v.v. | Dashboard KPI tổng quan, duyệt đơn nạp Coin ngân hàng, khóa thao tác đơn hết hạn, hoàn tiền VIP, duyệt truyện/chương, quản lý thể loại/tag/người dùng/banner, cấu hình thưởng chào mừng. |
| 16 | **Quản lý Thông báo (Notifications)** | **ĐÃ TRIỂN KHAI** | `Notification` | `NotificationController`, `NotificationService` | Hệ thống thông báo real-time qua WebSocket và lưu Database (bình luận, like, duyệt tác giả, duyệt truyện, đơn nạp Coin, hoàn tiền, tin nhắn mới). Chuẩn hóa URL chương đọc truyện tránh lỗi 404. |
| 17 | **Nhắn tin trực tiếp (Chat Realtime)** | **ĐÃ TRIỂN KHAI** | `Conversation`, `Message` | `ConversationController`, `MessageController` | Trò chuyện 1-1 thời gian thực qua Laravel Reverb. Cơ chế tin nhắn chờ (Request/Accept/Reject). Hỗ trợ đính kèm ảnh (tối đa 5 ảnh, max 5MB) và chia sẻ thẻ truyện tranh. |

---

## 6. LUỒNG TÀI CHÍNH & SỔ CÁI KẾ TOÁN

Hệ thống tài chính của BlueToon vận hành theo nguyên lý **Sổ cái bất biến kép (Double-entry Append-only Ledger)**. Không bao giờ được phép sửa đổi hoặc xóa các dòng giao dịch trong quá khứ.

### 6.1 Sơ đồ Dòng tiền & Giao dịch
```mermaid
flowchart TD
    subgraph TOPUP["1. Nạp Coin (VND -> Coin)"]
        U1["Độc giả chuyển khoản VND qua VietQR"] --> AD1["Admin đối chiếu & Duyệt"]
        AD1 --> W1["Cộng Coin vào ví Độc giả<br/>(CoinTransaction: bank_transfer_topup)"]
    end

    subgraph PURCHASE["2. Mua truyện VIP (Coin Allocation)"]
        W1 --> BUY["Độc giả mua truyện VIP"]
        BUY --> DEDUCT["Trừ 100% Coin ví Độc giả<br/>(CoinTransaction: comic_purchase)"]
        BUY --> SPLIT{"Phân chia doanh thu"}
        SPLIT -->|30% Platform Share| PLAT["Ghi nhận Doanh thu Nền tảng<br/>(ComicRevenueDistribution)"]
        SPLIT -->|70% Creator Share| CHECK_DEBT{"Creator có nợ cũ không?"}
        CHECK_DEBT -->|Có nợ| RECOVER["Khấu trừ nợ trước<br/>(CreatorDebtLedger: debt_recovered)"]
        CHECK_DEBT -->|Không nợ hoặc còn dư| CREDIT_C["Cộng Coin vào ví Creator<br/>(CoinTransaction: creator_revenue)"]
        RECOVER --> CREDIT_C
    end

    subgraph REFUND["3. Hoàn tiền VIP (Clawback & Debt)"]
        ADMIN_REFUND["Admin duyệt Hoàn tiền"] --> REF_READER["Hoàn 100% Coin cho Độc giả<br/>(CoinTransaction: refund)"]
        ADMIN_REFUND --> REV_PLAT["Đảo 30% doanh thu nền tảng<br/>(PlatformRevenueLedger: platform_reversal)"]
        ADMIN_REFUND --> CHECK_BAL{"Ví Creator có đủ 70% Coin?"}
        CHECK_BAL -->|Đủ số dư| CLAWBACK["Thu hồi 100% Coin từ ví Creator<br/>(CoinTransaction: creator_clawback)"]
        CHECK_BAL -->|Không đủ số dư| PARTIAL["Thu hồi toàn bộ số dư khả dụng<br/>(CoinTransaction: creator_clawback)"]
        PARTIAL --> DEBT["Phần thiếu ghi nhận thành NỢ TÁC GIẢ<br/>(CreatorDebtLedger: debt_incurred)<br/>wallets.debt_balance += shortfall"]
    end
```

### 6.2 Bảng phân loại các loại giao dịch `CoinTransaction`
| Loại giao dịch (`type`) | Ý nghĩa nghiệp vụ | Biến động ví | Bảng tham chiếu | Ghi nhận sổ cái |
|---|---|:---:|---|---|
| `welcome_bonus` | Thưởng chào mừng thành viên mới | **TĂNG (+)** | `users` | Khởi tạo khi đăng ký thành công (idempotency: `welcome_{userId}`) |
| `bank_transfer_topup` | Nạp Coin chuyển khoản ngân hàng qua VietQR | **TĂNG (+)** | `coin_payment_orders` | Ghi nhận khi Admin bấm duyệt tiền thực nhận (idempotency: `topup_order_{orderCode}`) |
| `comic_purchase` | Độc giả mua bản quyền trọn bộ truyện VIP | **GIẢM (-)** | `comic_purchases` | Ghi nhận khi độc giả xác nhận mua thành công |
| `creator_revenue` | Doanh thu chia sẻ cho Creator (sau khi trừ nợ) | **TĂNG (+)** | `comic_purchases` | Ghi nhận vào ví của Creator sở hữu truyện |
| `refund` | Hoàn lại Coin cho độc giả khi hủy đơn mua VIP | **TĂNG (+)** | `comic_purchases` | Khôi phục số dư ví cho độc giả (kèm thu hồi quyền đọc) |
| `creator_clawback` | Thu hồi doanh thu từ ví Creator do độc giả được hoàn tiền | **GIẢM (-)** | `comic_purchases` | Khấu trừ số dư ví của Creator |
| `faucet` *(Cũ)* | Nhận Coin miễn phí thử nghiệm hàng ngày | **TĂNG (+)** | — | **ĐÃ NGỪNG HOẠT ĐỘNG** (Chỉ tồn tại trong dữ liệu lịch sử) |
| `chapter_unlock` *(Cũ)* | Mở khóa chương truyện lẻ bằng Coin | **GIẢM (-)** | `chapter_unlocks` | Mô hình cũ trước khi chuyển sang mua trọn bộ |

### 6.3 Cơ chế chống gian lận & Xử lý giao dịch trùng lặp
1. **Khóa thao tác với đơn hết hạn:** Đơn nạp Coin có `status = 'expired'` hoặc quá hạn thời gian `expires_at` sẽ bị **khóa cứng 100% ở cả Backend lẫn Frontend**. API `confirm` và `reject` lập tức chặn và trả về HTTP 422 nếu đơn đã hết hạn. **[ĐÃ XÁC MINH: `CoinPaymentService.php:260-265`]**
2. **Khóa bản ghi theo thứ tự (Deterministic Lock Ordering):** Loại bỏ hoàn toàn nguy cơ deadlock khi hai giao dịch đối ứng chạy đồng thời.
3. **Idempotency Hash Check:** Bắt buộc kiểm tra hash payload SHA256 trước khi tái phát kết quả cũ.
4. **Bảo vệ toàn vẹn tài chính:** Tổng Creator share + Platform share luôn luôn bằng 100% giá mua ban đầu:
   ```php
   // ComicRefundService.php:166-168
   if ($creatorOriginalAmount + $platformReversalAmount !== $grossRefund) {
       abort(500, 'Lỗi toàn vẹn tài chính: Tổng phân bổ tác giả và nền tảng không khớp với giá mua ban đầu.');
   }
   ```

---

## 7. QUY TẮC COIN

- **Coin có phải là tiền Việt Nam Đồng không?**
  - **KHÔNG.** Coin là đơn vị tiền tệ ảo nội bộ của nền tảng BlueToon dùng để mở khóa nội dung số (truyện VIP).
  - Tuyệt đối không được gán đơn vị "VNĐ", "đ" hay ký hiệu tiền tệ quốc gia vào số Coin.
- **Kiểu dữ liệu trong Cơ sở dữ liệu:**
  - Lưu trữ dưới dạng số nguyên không âm `unsignedInteger` (hoặc `bigint`) trong CSDL MySQL. Không có phần thập phân.
- **Tỷ lệ quy đổi Coin / VNĐ:**
  - **1 Coin = 1.000 VNĐ** (Được định nghĩa tại `backend/config/coin.php:12`). **[ĐÃ XÁC MINH]**
- **Quy tắc định dạng số Coin:**
  - Định dạng phân tách hàng nghìn bằng dấu chấm theo chuẩn tiếng Việt `vi-VN` (ví dụ: `50`, `1.000`, `10.000`).
  - Hậu tố đơn vị bắt buộc: chữ **`Coin`** (hoặc viết tắt **`C`** tại các vị trí không gian chật hẹp như pill trên reader).
  - Biểu tượng nhận diện (Icon): Emoji đồng xu vàng **`🪙`** hoặc biểu tượng vương miện **`👑`** (khi đi kèm ngữ cảnh VIP).
- **Màu sắc hiển thị Coin:**
  - Luôn sử dụng màu vàng hổ phách / vàng kim:
    - HEX: **`#f59e0b`** (Tailwind Amber-500) hoặc **`#fbbf24`** (Amber-400).
    - Class CSS tương ứng: `.text-coin`, `.price-highlight`, `.balance-amount`.
  - Tuyệt đối không dùng màu xanh BlueToon (`#38bdf8`) hay màu đỏ (`#ef4444`) cho nhãn số dư Coin khả dụng.
- **Quy cách hiển thị Coin tại từng khu vực:**
  - **Trong Header Navbar (`AppHeader.vue`):** Hiển thị icon ví kèm số dư: `🪙 50 Coin`.
  - **Trong trang Ví (`WalletPage.vue:238-239`):** Card số dư lớn với chữ số `32px`, font weight 800, màu `#f59e0b`:
    ```html
    <span class="balance-amount">{{ walletStore.formattedBalance }}</span>
    <span class="balance-currency">Coin</span>
    ```
  - **Trong thẻ truyện (`ComicCard.vue:229-234`):** Pill góc dưới ảnh bìa:
    ```html
    <span class="badge-comic-price">
      <span class="coin-icon">🪙</span>
      <span>{{ comic.price }} Coin</span>
    </span>
    ```
  - **Trong Modal mua truyện (`ComicPurchaseModal.vue:104`):** `50 Coin` (màu `#f59e0b`).
  - **Trong Admin (`AdminCoinPaymentOrdersPage.vue:376`):**
    ```html
    <strong class="stat-val text-coin">🪙 {{ stats.total_issued_coins.toLocaleString('vi-VN') }}</strong>
    ```

---

## 8. QUY TẮC VND & FORMATTER TIỀN TỆ

### 8.1 Thực trạng Formatter tiền tệ trong Source Code
Hệ thống hiện tại **CHƯA CÓ MỘT HÀM FORMATTER TIỀN TỆ DUY NHẤT DÙNG CHUNG TOÀN HỆ THỐNG**. Các trang đang triển khai hàm format độc lập với các quy chuẩn hơi khác nhau:

| File triển khai | Tên hàm | Định dạng thực tế trả về | Ví dụ đầu ra |
|---|---|---|---|
| `frontend/src/pages/WalletPage.vue:191-193` | `formatVND(amount)` | `amount.toLocaleString('vi-VN') + 'đ'` | `10.000đ`, `95.000đ` |
| `frontend/src/components/wallet/PaymentPolicyModal.vue:38` | `formatVND(amount)` | `amount.toLocaleString('vi-VN') + 'đ'` | `10.000đ` |
| `frontend/src/components/wallet/BankQrPaymentModal.vue:145` | `formatMoney(amount)` | `amount.toLocaleString('vi-VN') + ' VNĐ'` | `10.000 VNĐ` |
| `frontend/src/pages/admin/AdminCoinPaymentOrdersPage.vue:259` | `formatVND(amount)` | `amount.toLocaleString('vi-VN') + ' VNĐ'` | `10.000 VNĐ` |

### 8.2 Quy chuẩn thống nhất cho AI phát triển tiếp theo
Khi hiển thị giá trị tiền Việt Nam Đồng (VND):
- **Locale bắt buộc:** `'vi-VN'`.
- **Dấu phân cách hàng nghìn:** Dấu chấm (`.`). Ví dụ: `10.000`, `190.000`.
- **Phần thập phân:** Không có (VND là số nguyên).
- **Ký hiệu tiền tệ:**
  - Khu vực nạp tiền / Độc giả: Sử dụng **`đ`** liền sau số tiền (ví dụ `10.000đ`, `95.000đ`).
  - Khu vực chuyển khoản / Ngân hàng / Admin: Sử dụng **`VNĐ`** có dấu cách (ví dụ `10.000 VNĐ`, `95.000 VNĐ`).
- **Xử lý giá trị null / undefined / 0:** Phải hiển thị `0đ` hoặc `0 VNĐ`, không để trống hoặc crash.
- **Quy tắc tuyệt đối:** Không bao giờ hiển thị tiền Việt Nam Đồng dưới dạng `10,000 VND` (phẩy kiểu Mỹ) hay `₫10.000` (ký hiệu đứng trước).

---

## 9. QUY TẮC CÁC LOẠI SỐ DƯ

Hệ thống phân biệt rạch ròi giữa **SỐ DƯ VÍ COIN CỦA NGƯỜI DÙNG** và **DOANH THU & NỢ CỦA TÁC GIẢ**.

### 9.1 Số dư ví Coin của người dùng (User Coin Balance)
- **Bản chất:** Nằm trong bảng `wallets.balance`.
- **Nguồn gốc làm tăng:** Thưởng chào mừng (`welcome_bonus`), Nạp tiền chuyển khoản ngân hàng thành công (`bank_transfer_topup`), Nhận chia sẻ doanh thu truyện (`creator_revenue`), Được Admin hoàn tiền (`refund`).
- **Nguồn gốc làm giảm:** Mua truyện VIP (`comic_purchase`), Bị thu hồi doanh thu do truyện bị hoàn tiền (`creator_clawback`).
- **Nhãn hiển thị:** `"Số dư Coin khả dụng"` hoặc `"Số dư ví"`.
- **Đơn vị:** `Coin`.

### 9.2 Doanh thu Tác giả (Creator Earnings Metrics)
Được quản lý thông qua `CreatorEarningsService.php` và hiển thị trên `CreatorEarningsPage.vue`:
1. **Doanh thu Creator gộp (`gross_creator_revenue`):**
   - Tổng số Coin tác giả được chia sẻ từ độc giả mua truyện VIP (70% giá bán truyện) trước khi bị trừ nợ hoặc hoàn tiền.
   - Icon: `🪙` | Đơn vị: `Coin`.
2. **Doanh thu đã thu hồi (`refunded_creator_revenue`):**
   - Tổng số Coin bị đảo ngược do độc giả yêu cầu hoàn tiền và được Admin phê duyệt.
   - Bao gồm: Số Coin thực tế trừ vào ví (`creator_clawback_amount`) + Số Coin ghi nợ do ví không đủ tiền (`creator_debt_created`).
   - Icon: `↩️` | Màu chữ: Đỏ nguy hiểm (`.text-danger`, `#ef4444`) | Đơn vị: `Coin`.
3. **Doanh thu thực nhận ròng (`net_creator_revenue`):**
   - Công thức: `net_creator_revenue = gross_creator_revenue - refunded_creator_revenue`.
   - Nếu kết quả âm (do số tiền hoàn vượt quá doanh thu trong kỳ lọc): Hiển thị cảnh báo màu vàng `.alert-warning` và chữ màu đỏ.
   - Icon: `💎` | Màu chữ: Xanh lá thành công (`.text-success`, `#10b981`) nếu dương, đỏ nếu âm.
4. **Nợ Creator hiện tại (`current_debt`):**
   - Nằm trong trường `wallets.debt_balance` và bảng `creator_debt_ledgers`.
   - Phát sinh khi độc giả hoàn tiền nhưng ví tác giả không đủ số dư để khấu trừ.
   - Khoản nợ này sẽ **tự động bị trừ dần (cấn trừ)** vào các lượt mua truyện tiếp theo của tác giả.
   - Icon: `⚠️` | Màu chữ: Vàng cảnh báo (`.text-warning`, `#f59e0b`).
5. **Coin khả dụng trong ví tác giả (`wallet_balance`):**
   - Số dư Coin thực tế hiện đang có trong ví tác giả, có thể dùng để đọc truyện VIP của người khác.

> [!CRITICAL]
> **Không nhầm lẫn số dư:** Tuyệt đối không được gộp `net_creator_revenue` với `wallet_balance`. Tác giả có thể có Doanh thu ròng 10.000 Coin trong tháng nhưng Số dư ví hiện tại là 0 Coin nếu họ đã dùng Coin đó để đọc truyện khác!

---

## 10. DESIGN SYSTEM TỔNG THỂ

BlueToon được xây dựng với ngôn ngữ thiết kế **Dark Mode hiện đại, tối giản và phẳng**, lấy cảm hứng từ các nền tảng Webtoon hàng đầu. Điểm nhấn thị giác là gam màu **Xanh Pastel Blue (Sky Blue)** nổi bật trên nền **Đen Ánh Xanh Navy Siêu Tối**.

### 10.1 Cấu trúc Token Thiết kế (`frontend/src/styles/tokens.css`)
Toàn bộ các quy tắc kiểu dáng gốc được định nghĩa tại `:root` trong `frontend/src/styles/tokens.css`.

- **Màu nền tổng thể:** Nền tối sâu `#0b0f19` giúp nội dung tranh vẽ webtoon nổi bật tối đa mà không gây mỏi mắt độc giả.
- **Bo góc (Border Radius):**
  - Nhãn, badge, tag nhỏ: `--radius-xs` (4px) hoặc `--radius-sm` (6px).
  - Input, select, button thông thường: `--radius-md` (8px).
  - Card truyện, modal, bảng thống kê: `--radius-lg` (12px) hoặc `--radius-xl` (16px).
  - Avatar, chip tròn, nút icon: `--radius-full` (9999px).
- **Đổ bóng & Phát sáng (Elevation & Shadows):**
  - Shadow nhỏ: `--shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.4)`.
  - Shadow trung bình: `--shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.5)`.
  - Shadow nổi: `--shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.6)`.
  - Hiệu ứng phát sáng BlueToon Glow: `--shadow-glow: 0 0 24px rgba(56, 189, 248, 0.18)`.
- **Khoảng cách (Spacing Scale):**
  - `--spacing-2xs`: 4px | `--spacing-xs`: 8px | `--spacing-sm`: 12px | `--spacing-md`: 16px
  - `--spacing-lg`: 24px | `--spacing-xl`: 32px | `--spacing-2xl`: 48px | `--spacing-3xl`: 64px

---

## 11. BẢNG MÀU CHÍNH THỨC (COLOR PALETTE)

| Thành phần thiết kế | Tên biến CSS Token | Giá trị HEX / RGBA thực tế | Vị trí khai báo gốc | Ý nghĩa & Quy tắc sử dụng |
|---|---|---|---|---|
| **Primary Color** | `--color-primary` | `#38bdf8` (Sky Blue) | `tokens.css:21` | Màu thương hiệu chính, nút hành động chính, viền active, link hover. |
| **Primary Hover** | `--color-primary-hover` | `#7dd3fc` | `tokens.css:22` | Trạng thái di chuột vào nút chính hoặc liên kết. |
| **Primary Active** | `--color-primary-active` | `#0284c7` | `tokens.css:23` | Trạng thái nhấn giữ nút hoặc viền thẻ được chọn (`is-selected`). |
| **Primary Soft** | `--color-primary-soft` | `rgba(56, 189, 248, 0.12)` | `tokens.css:24` | Nền mờ cho tag, badge, icon box, input focus ring. |
| **Primary Glow** | `--color-primary-glow` | `rgba(56, 189, 248, 0.25)` | `tokens.css:25` | Hiệu ứng phát sáng quanh bìa truyện, banner nổi bật. |
| **Background chính** | `--color-bg` | `#0b0f19` (Very Dark Navy) | `tokens.css:3` | Nền toàn bộ trang web (Body, App wrapper, Reader). |
| **Background bề mặt** | `--color-bg-surface` | `#111827` (Dark Slate) | `tokens.css:4` | Nền Header, Footer, Sidebar, Topbar, Modal card. |
| **Background nâng cao** | `--color-bg-elevated` | `#1f2937` | `tokens.css:5` | Nền Input, Select, Textarea, Tooltip, Nút phụ (`btn-cancel`). |
| **Background Card** | `--color-bg-card` | `#151e32` | `tokens.css:6` | Nền các thẻ bài viết, thẻ truyện ComicCard, KPI cards. |
| **Background Card Hover**| `--color-bg-card-hover` | `#1c2842` | `tokens.css:7` | Trạng thái hover của thẻ card. |
| **Border chính** | `--color-border` | `#1e293b` | `tokens.css:10` | Đường viền ngăn cách các khối, viền card, viền table. |
| **Border mờ nhẹ** | `--color-border-subtle` | `#2d3b55` | `tokens.css:11` | Đường viền phụ hoặc divider mỏng. |
| **Border nổi bật** | `--color-border-accent` | `#38bdf8` | `tokens.css:12` | Viền focus hoặc viền khung được làm nổi bật. |
| **Text chính** | `--color-text-primary` | `#f8fafc` (Near White) | `tokens.css:15` | Tiêu đề chính, văn bản đọc chính, nhãn quan trọng. |
| **Text phụ** | `--color-text-secondary`| `#94a3b8` (Slate-400) | `tokens.css:16` | Mô tả, phụ đề, tác giả, ngày tháng, nhãn phụ. |
| **Text làm mờ** | `--color-text-muted` | `#64748b` (Slate-500) | `tokens.css:17` | Placeholder, số đếm không khả dụng, icon phụ. |
| **Text tương phản** | `--color-text-inverse` | `#0b0f19` | `tokens.css:18` | Màu chữ trên nền nút sáng màu (`--color-primary`, warning). |
| **Màu Thành công** | `--color-success` | `#10b981` (Emerald) | `tokens.css:28` | Trạng thái "Đã duyệt", "Đã thanh toán", số dương. |
| **Màu Thành công mờ** | `--color-success-soft` | `rgba(16, 185, 129, 0.15)`| `tokens.css:29` | Nền badge trạng thái thành công. |
| **Màu Cảnh báo** | `--color-warning` | `#f59e0b` (Amber) | `tokens.css:30` | Trạng thái "Chờ duyệt", cảnh báo nợ, số dư Coin. |
| **Màu Cảnh báo mờ** | `--color-warning-soft` | `rgba(245, 158, 11, 0.15)`| `tokens.css:31` | Nền badge trạng thái chờ xử lý. |
| **Màu Nguy hiểm/Lỗi** | `--color-danger` | `#ef4444` (Red) | `tokens.css:32` | Trạng thái "Bị từ chối", nút Xóa, lỗi hệ thống. |
| **Màu Nguy hiểm mờ** | `--color-danger-soft` | `rgba(239, 68, 68, 0.15)` | `tokens.css:33` | Nền thông báo lỗi, badge từ chối phê duyệt. |
| **Màu Coin / VIP Gold**| *(Dùng trực tiếp)* | `#f59e0b` / `#fbbf24` | `tokens.css:30`, `vip.php`| Biểu tượng Coin 🪙, số tiền Coin, nhãn VIP 👑. |

---

## 12. TYPOGRAPHY & FONT CHỮ

- **Font Family không chân (Sans-serif chính):**
  ```css
  --font-family-sans: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, Cantarell, sans-serif;
  ```
  *(Được khai báo tại `tokens.css:38`). Sử dụng bộ font hệ thống tối ưu hiệu năng tải trang webtoon.*
- **Font Family đơn cách (Monospace cho mã giao dịch, số tài khoản):**
  ```css
  --font-family-mono: 'JetBrains Mono', 'Fira Code', Menlo, Monaco, Consolas, monospace;
  ```
  *(Được khai báo tại `tokens.css:39`). Bắt buộc áp dụng cho: Mã đơn hàng nạp Coin (`order_code`), Mã giao dịch (`transaction_id`), Nội dung chuyển khoản ngân hàng.*
- **Thang kích thước Font chữ (Font Size Scale):**
  - `--font-size-xs`: `0.75rem` (12px) — Badge, nhãn phụ, thời gian đăng, caption.
  - `--font-size-sm`: `0.875rem` (14px) — Nội dung bảng, bình luận, menu, nút bấm nhỏ.
  - `--font-size-base`: `1rem` (16px) — Nội dung bài viết, văn bản chuẩn.
  - `--font-size-lg`: `1.125rem` (18px) — Tiêu đề card, sub-header.
  - `--font-size-xl`: `1.25rem` (20px) — Tiêu đề phân mục, modal header.
  - `--font-size-2xl`: `1.5rem` (24px) — Tiêu đề trang, số dư nổi bật.
  - `--font-size-3xl`: `1.875rem` (30px) — Tiêu đề Hero Banner.
  - `--font-size-4xl`: `2.25rem` (36px) — Tiêu đề trang chủ lớn.
- **Độ đậm chữ (Font Weight):**
  - `400` (Regular): Văn bản bình thường.
  - `500` (Medium): Nhãn trường nhập liệu, nút bấm phụ.
  - `600` (Semibold): Tiêu đề nhỏ, tên người dùng, trạng thái badge.
  - `700` (Bold): Tiêu đề chính, chỉ số KPI, giá tiền.

---

## 13. LAYOUT, CONTAINER & BACKGROUND

### 13.1 Khung bao nội dung (`.container`)
- Được định nghĩa tại `frontend/src/styles/main.css:5-19`:
  - `max-width: var(--container-max-width)` (`1200px`).
  - Căn giữa: `margin-left: auto; margin-right: auto;`.
  - Padding di động: `16px` (`--spacing-md`), padding tablet/desktop: `24px` (`--spacing-lg`).
- **Ngoại lệ mở rộng (Fluid Grid):**
  - **Trang Cộng đồng (`CommunityPage.vue`):** Đã loại bỏ giới hạn 1200px theo task `CAI-COMMUNITY-02` để tận dụng màn hình rộng từ 1280px - 2560px với layout 3 cột linh hoạt.
  - **Trang Đọc truyện (`ComicReaderPage.vue`):** Khung ảnh cuộn webtoon có chiều rộng giới hạn tối đa `800px` căn giữa màn hình để đem lại trải nghiệm đọc truyện dọc tốt nhất.

### 13.2 Cấu trúc Header & Navigation (`AppHeader.vue`)
- **Sticky Header:** Cố định đỉnh màn hình `position: sticky; top: 0; z-index: 100; backdrop-filter: blur(8px); background-color: rgba(17, 24, 39, 0.95);`.
- **Cấu trúc Navbar:**
  - Trái: Logo BlueToon (icon sách mở + chữ "BlueToon").
  - Giữa: Menu điều hướng chính: **Trang chủ (`/`)**, **Danh mục truyện (`/comics`)**, **Cộng đồng (`/community`)**, **Tủ sách (`/library`)**.
  - Phải:
    - Nếu chưa đăng nhập: Nút "Đăng nhập" (`/login`), "Đăng ký" (`/register`).
    - Nếu đã đăng nhập:
      - Icon Ví Coin: `🪙 {walletStore.formattedBalance} Coin` -> click dẫn đến `/wallet`.
      - Icon Chuông thông báo (`NotificationBell.vue`) kèm chấm đỏ realtime khi có thông báo mới.
      - Icon Trò chuyện (`/chat`) kèm badge số tin nhắn chưa đọc.
      - User Dropdown Profile: Avatar tròn, tên người dùng, các liên kết: "Hồ sơ cá nhân", "Người dùng", "Studio sáng tác" (nếu là Creator), "Trang quản trị" (nếu là Admin), "Đăng xuất".

### 13.3 Khác biệt thiết kế giữa Giao diện Người dùng và Admin
| Tiêu chí | Giao diện Người dùng (User / Reader / Creator) | Giao diện Quản trị viên (Admin) |
|---|---|---|
| **Tone màu chủ đạo** | **Sky Blue (`#38bdf8`)** | **Amber / Gold (`#fbbf24`, `#f59e0b`)** |
| **Bố cục điều hướng** | Top Header Navbar ngang (`AppHeader.vue`) | Fixed Sidebar dọc bên trái 260px (`AdminLayout.vue`) |
| **Màu Active Menu** | Nền `rgba(56, 189, 248, 0.12)`, chữ `#38bdf8` | Nền `rgba(245, 158, 11, 0.12)`, viền trái `3px solid #f59e0b`, chữ `#fbbf24` |
| **Bảng dữ liệu** | Card lướt mượt, grid ảnh responsive | Bảng table dạng lưới quản trị chi tiết (`data-table`), phân trang 20 dòng/trang |
| **Khai báo CSS** | Sử dụng triệt để biến CSS Token | Thường dùng mã HEX cố định (`#1e293b`, `#334155`, `#0f172a`) |

---

## 14. DANH MỤC COMPONENT DÙNG CHUNG

### 14.1 Component hiển thị & Dữ liệu
1. **`ComicCard.vue` (`frontend/src/components/ComicCard.vue`):**
   - **Mục đích:** Thẻ hiển thị truyện tranh chuẩn mực trên Trang chủ, Danh mục, Tìm kiếm.
   - **Props:** `comic: ComicListItem`, `searchMode?: 'normal' | 'ai'`.
   - **Đặc điểm:** Tỉ lệ ảnh bìa 2:3, badge trạng thái góc trên trái, cụm badge góc trên phải (★ Hot, 👑 Đã mua / 👑 VIP, AI match percentage), thanh info chân ảnh bìa (giá Coin bên trái, số chương bên phải), lượt xem rút gọn (1k, 1m, 1b), đánh giá sao và nút chia sẻ bài viết/tin nhắn.
2. **`StatusBadge.vue` (`frontend/src/components/common/StatusBadge.vue`):**
   - **Mục đích:** Hiển thị badge trạng thái phê duyệt và tiến độ truyện/chương.
   - **Props:** `status?: ApprovalStatus | ChapterStatus`, `progressStatus?: ComicProgressStatus`, `hasPendingChanges?: boolean`.
   - **Màu sắc chuẩn:** Bản nháp (Xám), Chờ duyệt (Vàng), Đã duyệt/Xuất bản (Xanh lá), Bị từ chối (Đỏ), Có bản sửa đổi (Xanh BlueToon).
3. **`StarRatingDisplay.vue` (`frontend/src/components/common/StarRatingDisplay.vue`):**
   - **Mục đích:** Hiển thị 5 ngôi sao đánh giá tĩnh dựa trên điểm số trung bình (hỗ trợ hiển thị sao lẻ thập phân).

### 14.2 Component Hộp thoại Modal & Form
4. **`ConfirmModal.vue` (`frontend/src/components/common/ConfirmModal.vue`):**
   - **Mục đích:** Modal xác nhận hành động nguy hiểm hoặc quan trọng (Xóa, Hủy, Thu hồi).
   - **Props:** `isOpen: boolean`, `title: string`, `message: string`, `confirmText?: string`, `confirmType?: 'danger' | 'primary' | 'warning'`.
5. **`ComicPurchaseModal.vue` (`frontend/src/components/common/ComicPurchaseModal.vue`):**
   - **Mục đích:** Modal xác nhận mua trọn bộ truyện VIP bằng Coin cho độc giả.
   - **Props:** `isOpen: boolean`, `comicId: number | string`, `comicTitle: string`, `price: number`, `userBalance: number`.
   - **Xử lý:** Tự động sinh `idempotency_key`, kiểm tra số dư đủ hay thiếu. Nếu thiếu, hiển thị thông báo và nút dẫn đến trang nạp Coin `/wallet`.
6. **`BankQrPaymentModal.vue` (`frontend/src/components/wallet/BankQrPaymentModal.vue`):**
   - **Mục đích:** Modal hiển thị mã VietQR động, đồng hồ đếm ngược 15 phút, các nút sao chép nhanh và nút "Tôi đã chuyển khoản".
7. **`PaymentPolicyModal.vue` (`frontend/src/components/wallet/PaymentPolicyModal.vue`):**
   - **Mục đích:** Modal chính sách thanh toán 7 điều khoản bắt buộc độc giả tích chọn trước khi tạo đơn nạp Coin.
8. **`RejectionReasonModal.vue` (`frontend/src/components/common/RejectionReasonModal.vue`):**
   - **Mục đích:** Modal xem lý do Admin từ chối truyện/chương/creator application kèm nút điều hướng sửa nhanh.
9. **`ReportModal.vue` (`frontend/src/components/common/ReportModal.vue`):**
   - **Mục đích:** Modal gửi báo cáo vi phạm (nội dung độc hại, bản quyền, ngôn từ thù ghét).
10. **`ShareRecipientModal.vue` (`frontend/src/components/chat/ShareRecipientModal.vue`):**
    - **Mục đích:** Modal chọn bạn bè để chia sẻ truyện tranh hoặc bài viết qua tin nhắn riêng tư.

### 14.3 Component Hệ thống & Tương tác
11. **`NotificationBell.vue` (`frontend/src/components/NotificationBell.vue`):**
    - Chuông thông báo header, panel danh sách thông báo, tự động đánh dấu đã đọc, điều hướng chuẩn xác tới vị trí bình luận/chương truyện.
12. **`CommentSection.vue` (`frontend/src/components/community/CommentSection.vue`):**
    - Khu vực bình luận đa tầng, hỗ trợ cuộn mượt và highlight bình luận đích khi mở từ thông báo.
13. **`CommentForm.vue` (`frontend/src/components/community/CommentForm.vue`):**
    - Form nhập bình luận với bộ đếm ký tự (tối đa 2.000 ký tự), rate-limit countdown timer và phím tắt `Ctrl + Enter`.

---

## 15. QUY TẮC RESPONSIVE

Hệ thống hỗ trợ 3 dải độ phân giải tiêu chuẩn:
- **Mobile (< 640px):**
  - Menu Topbar thu gọn vào nút Drawer hoặc thanh menu dưới.
  - Lưới truyện (`packages-grid`, `comics-grid`) hiển thị **2 cột**.
  - Sidebar Admin và Creator Studio tự động ẩn, mở qua nút Hamburger ☰ kèm lớp phủ backdrop làm mờ màn hình.
  - Bảng dữ liệu table trong Admin chuyển sang dạng cuộn ngang (`overflow-x: auto; -webkit-overflow-scrolling: touch;`).
  - Modal chiếm 95% - 100% chiều rộng màn hình, padding giảm còn 12px.
- **Tablet (640px - 1024px):**
  - Lưới truyện hiển thị **3 hoặc 4 cột**.
  - Bố cục 3 cột của trang Cộng đồng thu gọn thành 1 hoặc 2 cột.
- **Desktop (≥ 1024px / 1280px / 1440px):**
  - Lưới truyện trang chủ hiển thị chuẩn mực **5 cột** (`grid-template-columns: repeat(5, 1fr)`).
  - Lưới gói nạp Coin hiển thị **6 cột** (`grid-template-columns: repeat(6, 1fr)`).
  - Khung đọc truyện Webtoon giữ độ rộng tối đa `800px` căn giữa.
  - Sidebar Admin/Creator giữ cố định 260px ở cạnh trái màn hình.

---

## 16. QUY TẮC BẮT BUỘC KHI PHÁT TRIỂN TÍNH NĂNG MỚI

Bất kỳ lập trình viên hay Agent AI nào tiếp nhận phát triển tính năng mới cho ComicAI / BlueToon **BẮT BUỘC PHẢI TUÂN THỦ 12 NGUYÊN TẮC SAU**:

1. **Tuyệt đối không tự sáng tạo mã màu mới:** Phải sử dụng các biến CSS Token trong `frontend/src/styles/tokens.css`. Không tự ý đưa các màu lạ (như tím, hồng cánh sen, xanh nõn chuối) vào giao diện.
2. **Không tự cài đặt Tailwind CSS:** Hệ thống đã được thiết kế bằng Custom CSS Token. Việc cài đặt Tailwind hoặc tự ý viết các class Tailwind không tồn tại (như `text-yellow-500`, `bg-gray-800`) là vi phạm quy chuẩn dự án.
3. **Giữ nguyên màu nền Dark Theme:** Mọi màn hình người dùng mới phải kế thừa nền `--color-bg: #0b0f19`. Không tạo background trắng, xám sáng hay đổi màu nền khác biệt.
4. **Giữ vững sự phân biệt phong cách User vs Admin:**
   - Trang người dùng: Dùng tông màu chủ đạo Xanh Pastel Blue (`#38bdf8`).
   - Trang quản trị (Admin): Giữ phong cách chuyên nghiệp với điểm nhấn Hổ phách/Vàng kim (`#fbbf24`, `#f59e0b`).
5. **Bảo tồn font chữ hệ thống:** Không import thêm Google Fonts (Roboto, Montserrat, Inter) làm tăng payload mạng trừ khi có quyết định ADR được duyệt.
6. **Bảo tồn quy tắc bo góc và đổ bóng:** Dùng đúng `--radius-md` (8px) cho input/button, `--radius-lg` (12px) cho card/modal.
7. **Tái sử dụng Component dùng chung:** Bắt buộc tái sử dụng `ComicCard.vue`, `StatusBadge.vue`, `ConfirmModal.vue`, `ComicPurchaseModal.vue` khi hiển thị truyện, badge hoặc modal xác nhận. Không code lại từ đầu.
8. **Phân định rạch ròi Coin vs VND:**
   - Coin là tài sản số nội bộ: hiển thị dạng số nguyên có dấu chấm phân cách hàng nghìn kèm chữ `Coin` (hoặc `C`) và icon `🪙`. Màu sắc là `#f59e0b`.
   - VND là tiền thật nạp qua ngân hàng: hiển thị có đuôi `đ` (hoặc ` VNĐ`) sau khi qua `toLocaleString('vi-VN')`.
9. **Tuyệt đối không tính toán số dư / doanh thu ở Frontend:** Frontend chỉ đóng vai trò hiển thị Authoritative State từ Backend trả về. Mọi logic cộng trừ số dư, chia tỷ lệ 70/30, khấu trừ nợ phải thực hiện 100% tại Backend Services với DB Transaction và Pessimistic Locking.
10. **Bảo toàn mô hình mua trọn bộ `COMIC_PURCHASE_ONLY`:** Không được tự ý triển khai lại chức năng mở khóa từng chương truyện lẻ bằng Coin nếu chưa có yêu cầu nghiệp vụ chính thức.
11. **Bảo đảm tính nguyên tử và chống trùng lặp:** Mọi API thanh toán hoặc thay đổi số dư mới đều phải yêu cầu `idempotency_key` và bọc trong `DB::transaction`.
12. **Không tự ý triển khai module Rút tiền Tác giả:** Module này hiện chưa có trong thiết kế CSDL và hệ thống. Nếu có yêu cầu liên quan, phải báo cáo và lập kế hoạch ADR trước khi thực hiện.

---

## 17. CÁC ĐIỂM SAI LỆCH, LỖI & KHÔNG ĐỒNG NHẤT ĐÃ PHÁT HIỆN
*(Ghi nhận nguyên trạng phục vụ bảo trì, KHÔNG tự ý sửa trong task audit)*

1. **Biến CSS `--color-bg-base` không tồn tại trong `tokens.css`:**
   - **Vị trí:**
     - `frontend/src/layouts/AdminLayout.vue:421`: `background-color: var(--color-bg-base);`
     - `frontend/src/views/CommunityPage.vue:810`: `background-color: var(--color-bg-base);`
   - **Nguyên nhân:** File `tokens.css` chỉ khai báo `--color-bg: #0b0f19`, không có biến `--color-bg-base`. Trình duyệt fallback về màu mặc định/trong suốt.
2. **Biến CSS `--color-text` không tồn tại trong `tokens.css`:**
   - **Vị trí:** `frontend/src/pages/WalletPage.vue:834, 844, 883`.
   - **Nguyên nhân:** `tokens.css` định nghĩa `--color-text-primary: #f8fafc`. Sử dụng `--color-text` khiến một số đoạn text phụ thuộc vào kế thừa thay vì ăn đúng token.
3. **Class Tailwind mồ côi (Orphan Utility Classes):**
   - **Vị trí:**
     - `frontend/src/pages/ComicReaderPage.vue:608`: `<span class="p-val font-bold text-yellow-500">...</span>`
     - `frontend/src/pages/creator/CreatorComicFormPage.vue:780`: `<span class="checkbox-text font-bold text-yellow-500">...</span>`
   - **Nguyên nhân:** Developer trước viết class của Tailwind CSS nhưng dự án không cài Tailwind và trong scoped CSS không có định nghĩa `.text-yellow-500`. Kết quả chữ hiển thị màu trắng mặc định thay vì màu vàng Coin!
4. **Màu Indigo (`#6366f1`, `#4f46e5`) sót lại trong một số component:**
   - **Vị trí:**
     - `frontend/src/pages/admin/AdminReportsPage.vue:1084, 1551, 1693, 1759`: Sử dụng màu tím Indigo `#6366f1` cho viền active và border.
     - `frontend/src/pages/WalletPage.vue:855, 890, 1615`: Sử dụng màu Indigo `rgba(99, 102, 241, 0.06)` và `#4f46e5` cho nút xem bảng quy đổi và rate badge.
   - **Nguyên nhân:** Tàn dư từ template giao diện cũ chưa được đồng bộ hoàn toàn sang chuẩn màu BlueToon (`#38bdf8`).
5. **Không đồng nhất trong hàm Formatter tiền tệ VND:**
   - **Vị trí:** `WalletPage.vue` và `PaymentPolicyModal.vue` trả về đuôi `đ`, trong khi `BankQrPaymentModal.vue` và `AdminCoinPaymentOrdersPage.vue` trả về đuôi ` VNĐ`. Hệ thống thiếu một hàm utility tập trung tại `frontend/src/utils/currency.ts`.
6. **Bất thường trong cấu trúc thư mục trang (`views/` vs `pages/`):**
   - **Vị trí:** Toàn bộ các trang nằm trong `frontend/src/pages/`, ngoại trừ 2 file `CommunityPage.vue` và `PostDetailPage.vue` nằm riêng lẻ tại `frontend/src/views/`.
7. **Hardcode màu sắc trong các trang Admin:**
   - **Vị trí:** `AdminDashboardPage.vue`, `AdminWalletTransactionsPage.vue`, `AdminReportsPage.vue`.
   - **Nguyên nhân:** Các trang quản trị này hardcode trực tiếp các mã HEX `#1e293b`, `#334155`, `#0f172a` vào CSS scoped thay vì dùng các biến token `--color-bg-elevated`, `--color-border`.

---

## 18. DANH MỤC FILE CỐT LÕI & ĐƯỜNG DẪN

### Backend
- Cấu hình nạp Coin: [backend/config/coin.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/config/coin.php)
- Cấu hình VIP & Doanh thu: [backend/config/vip.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/config/vip.php)
- Router API: [backend/routes/api.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/routes/api.php)
- Kênh Broadcast: [backend/routes/channels.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/routes/channels.php)
- Service Ví Coin: [backend/app/Services/WalletService.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/app/Services/WalletService.php)
- Service Mua truyện VIP: [backend/app/Services/ComicPurchaseService.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/app/Services/ComicPurchaseService.php)
- Service Hoàn tiền VIP: [backend/app/Services/ComicRefundService.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/app/Services/ComicRefundService.php)
- Service Đơn nạp Coin QR: [backend/app/Services/CoinPaymentService.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/app/Services/CoinPaymentService.php)
- Service Doanh thu Tác giả: [backend/app/Services/CreatorEarningsService.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/app/Services/CreatorEarningsService.php)
- Service Thông báo: [backend/app/Services/NotificationService.php](file:///d:/Study/UTC/ky4/doan/comicai/backend/app/Services/NotificationService.php)

### Frontend
- Design Tokens: [frontend/src/styles/tokens.css](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/styles/tokens.css)
- Base Styles: [frontend/src/styles/base.css](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/styles/base.css)
- Router & Guards: [frontend/src/router/index.ts](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/router/index.ts)
- Pinia Store Ví Coin: [frontend/src/stores/wallet.ts](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/stores/wallet.ts)
- Types Thanh toán & Đơn nạp: [frontend/src/types/payment.ts](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/types/payment.ts)
- Types Ví & Giao dịch: [frontend/src/types/wallet.ts](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/types/wallet.ts)
- Layout Quản trị Admin: [frontend/src/layouts/AdminLayout.vue](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/layouts/AdminLayout.vue)
- Layout Sáng tác Creator: [frontend/src/layouts/CreatorLayout.vue](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/layouts/CreatorLayout.vue)
- Card Truyện chuẩn: [frontend/src/components/ComicCard.vue](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/components/ComicCard.vue)
- Modal Mua truyện VIP: [frontend/src/components/common/ComicPurchaseModal.vue](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/components/common/ComicPurchaseModal.vue)
- Trang Ví Coin & Nạp tiền: [frontend/src/pages/WalletPage.vue](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/pages/WalletPage.vue)
- Trang Doanh thu Tác giả: [frontend/src/pages/creator/CreatorEarningsPage.vue](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/pages/creator/CreatorEarningsPage.vue)
- Trang Quản lý Đơn nạp Admin: [frontend/src/pages/admin/AdminCoinPaymentOrdersPage.vue](file:///d:/Study/UTC/ky4/doan/comicai/frontend/src/pages/admin/AdminCoinPaymentOrdersPage.vue)

---

## 19. NHỮNG PHẦN CHƯA XÁC ĐỊNH / CHƯA TRIỂN KHAI

1. **Chức năng Rút tiền của Tác giả (Creator Withdrawal):**
   - **Trạng thái:** **[CHƯA XÁC ĐỊNH / CHƯA TRIỂN KHAI]**.
   - **Bằng chứng:** Trong toàn bộ thư mục `backend/` và `frontend/`, không có bất kỳ bảng CSDL nào lưu tài khoản ngân hàng của tác giả hay lệnh yêu cầu rút tiền; không có model, route, controller hay UI rút tiền. Doanh thu bán truyện hiện tại được kết chuyển trực tiếp thành Coin trong ví tác giả.
2. **Cổng thanh toán tự động MoMo API:**
   - **Trạng thái:** **[ĐÃ THAY THẾ]**.
   - **Bằng chứng:** Phương thức MoMo trước đây chỉ là mockup thông báo và hiện đã được thay thế 100% bằng phương thức Chuyển khoản ngân hàng qua mã VietQR cá nhân kèm duyệt đơn thủ công trong Admin (`CAI-COIN-BANK-TRANSFER-QR-01`).
3. **Mở khóa từng chương lẻ (Chapter Unlock):**
   - **Trạng thái:** **[CHUYỂN ĐỔI SANG MUA TRỌN BỘ]**.
   - **Bằng chứng:** Nghiệp vụ mở khóa chương lẻ bằng Coin hiện được duy trì để tương thích dữ liệu cũ trong bảng `chapter_unlocks`, trong khi nghiệp vụ chính thức đang vận hành trên toàn bộ UI là độc giả mua quyền sở hữu vĩnh viễn trọn bộ truyện VIP (`ComicPurchase`).
