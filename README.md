# Kova Marketplace — Backend API

RESTful API powering the **Kova** multi-vendor marketplace platform, built with **Laravel 13**, **PHP 8.3+**, **MariaDB / MySQL**, **Laravel Sanctum**, **Bakong KHQR**, **Cloudinary**, and **Telegram**.

---

## Tech Stack

- **Framework:** Laravel `^13.17` (`PHP ^8.3`, `ext-bcmath`)
- **Authentication:** `laravel/sanctum` (`^4.0`) + Google OAuth via `laravel/socialite` (`^5.32`)
- **Payments:** Bakong KHQR Open API (`khqr-gateway/bakong-khqr-php` `^1.0`)
- **Media Storage & Transcoding:** Cloudinary (`cloudinary/cloudinary_php` `^3.3`) — image optimization & voice-message MP3 transcoding
- **Notifications & OTP:** Email OTP, SMS OTP (`plasgate`, `twilio`, `vonage`), and Telegram Bot notifications/webhook
- **Testing:** PHPUnit `^12.5.12` + Mockery

---

## Key Architecture & Features

- **Multi-Role Access Control:** Strictly isolated `customer`, `store_owner`, and `admin` roles enforced by `RoleMiddleware`, `ApprovedStoreMiddleware`, `EnsureActiveUserMiddleware`, and `TenantIsolationMiddleware` (`bootstrap/app.php`).
- **Multi-Store Checkout & Deferred KHQR Sessions:**
    - Splits single customer checkouts into a **Parent Order** + per-store **Child Orders** (`OrderService`).
    - Supports deferred Bakong KHQR `CheckoutSession` materialization (orders, stock deduction, and cart cleanup finalize atomically on payment verification or timeout).
    - Decimal-safe (`ext-bcmath`) platform commission & store ledger accounting (`CommissionService`).
- **Shipping Engine:** Cambodia's 25 provinces seeded (`CambodiaProvincesSeeder`) with platform-wide & store-specific shipping methods, free-delivery thresholds, and province-level rate overrides (`ShippingService`).
- **Media & Voice Messaging:**
    - Uploads images, PDFs, videos, and chat audio up to **20 MB** (`MediaController`, `MediaService`).
    - Chat voice recordings are transcoded to universal `mp3` on Cloudinary and linked in `support_ticket_messages.metadata`.
    - Scheduled background cleanup deletes removed/orphan Cloudinary assets when unreferenced.
- **Customer ↔ Store & Platform Messaging:** Support ticket threads (`SupportTicket`, `SupportTicketMessage`) supporting text, images, voice notes, order/product context cards, read receipts, and soft-deletion per side.
- **Scheduled Maintenance:** Daily purge of accounts whose 30-day deletion grace period has elapsed (`users:purge-scheduled-deletions` in `routes/console.php`).

---

## Project Structure

```text
backend/
├── app/
│   ├── Console/Commands/       # PurgeScheduledUserDeletions, Telegram bot commands
│   ├── Http/
│   │   ├── Controllers/Api/v1/ # Auth, Catalog, Cart, Checkout, Orders, Customer, Media, StoreOwner/, Admin/
│   │   ├── Middleware/         # active.user, role, store.approved, tenant.isolate
│   │   └── Requests/           # FormRequest validation classes
│   ├── Jobs/                   # VerifyBakongPaymentJob
│   ├── Mail/                   # Verification & notification mailables
│   ├── Models/                 # Eloquent models (48-table schema)
│   └── Services/               # Order, Shipping, Cart, Bakong, Commission, Cloudinary, Auth, Notification
├── bootstrap/app.php           # Middleware aliases & standardized JSON API exception rendering
├── database/
│   ├── migrations/             # Schema definitions & composite performance indexes
│   └── seeders/                # RolesAndPermissionsSeeder, PlatformSettingsSeeder, CambodiaProvincesSeeder
├── resources/views/emails/     # Blade email templates
├── routes/
│   ├── api.php                 # Versioned API routes (/api/v1/*)
│   └── console.php             # Artisan commands & daily schedule
└── tests/Feature/              # Feature & integration test suites
```

---

## Prerequisites

- PHP `>= 8.3` with `bcmath`, `pdo_mysql` (or `pdo_sqlite`), `openssl`, `mbstring`, `fileinfo`
- Composer
- MariaDB `10.11+` / MySQL `8.0+` (or SQLite for local/testing)

---

## Getting Started

1. **Install PHP dependencies:**

    ```bash
    cd backend
    composer install
    ```

2. **Configure environment variables:**

    ```bash
    cp .env.example .env
    php artisan key:generate
    ```

    Update `.env` with your database credentials and service keys (see **Environment Variables** below).

3. **Run migrations & seeders:**

    ```bash
    php artisan migrate
    php artisan db:seed
    ```

    `DatabaseSeeder` seeds roles/permissions, default platform settings, and Cambodia provinces.

4. **Start the local API server:**

    ```bash
    php artisan serve
    ```

    The API will be available at `http://127.0.0.1:8000` (health check at `/up`, API prefix `/api/v1`).

    If you run asynchronous queued jobs (`VerifyBakongPaymentJob`) with `QUEUE_CONNECTION=database`, also run:

    ```bash
    php artisan queue:work
    ```

---

## Environment Variables (`.env.example`)

| Group               | Variables                                                                                          | Notes                                                                            |
| :------------------ | :------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------- |
| **App & CORS**      | `APP_URL`, `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS`                                              | Defaults to `http://localhost:8000` (API) and `http://localhost:5173` (frontend) |
| **Database**        | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`                 | Supports `mysql` / `mariadb` or `sqlite`                                         |
| **Google OAuth**    | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`                                  | Socialite callback `${APP_URL}/api/v1/auth/google/callback`                      |
| **Cloudinary**      | `CLOUDINARY_CLOUD_NAME`, `CLOUDINARY_API_KEY`, `CLOUDINARY_API_SECRET`, `CLOUDINARY_UPLOAD_PREFIX` | Defaults upload prefix to `kova`                                                 |
| **Bakong KHQR**     | `BAKONG_ENVIRONMENT`, `BAKONG_API_URL`, `BAKONG_HTTP_TIMEOUT`, `BAKONG_QR_EXPIRATION_MINUTES`      | Defaults to `https://api-bakong.nbc.gov.kh`, 15 min expiry                       |
| **Login & SMS OTP** | `AUTH_LOGIN_OTP_ENABLED`, `SMS_DRIVER`, `PLASGATE_*`, `TWILIO_*`, `VONAGE_*`                       | `AUTH_LOGIN_OTP_ENABLED=false` by default                                        |

---

## API Overview (`/api/v1`)

All endpoints live in [`routes/api.php`](routes/api.php):

- **Public Storefront:** `/settings`, `/auth/*`, `/stores/*`, `/categories/*`, `/products/*`, `/cart/*`, `/shipping/*`, `/promotions/*`, `/reviews/products/{productId}`, `/payments/bakong/*`
- **Authenticated Customer (`auth:sanctum`, `active.user`):** `/users/*`, `/store-applications/*`, `/wishlist/*`, `/checkout/*`, `/orders/*`, `/media/*`, `/stores/{id}/follow`, `/customer/*`, `/notifications/*`, `/reports/sales`
- **Seller Center (`role:store_owner`, `store.approved`, `tenant.isolate`):** `/store-owner/dashboard`, `/store-owner/profile`, `/store-owner/products/*`, `/store-owner/inventory/*`, `/store-owner/orders/*`, `/store-owner/bakong/*`, `/store-owner/promotions/*`, `/store-owner/payouts/*`, `/store-owner/reviews`, `/store-owner/followers`, `/store-owner/tickets/*`
- **Root Admin Console (`role:admin`):** `/admin/dashboard`, `/admin/store-applications/*`, `/admin/stores/*`, `/admin/categories/*`, `/admin/users/*`, `/admin/bakong/*`, `/admin/shipping/*`, `/admin/settings`, `/admin/disputes/*`, `/admin/tickets/*`, `/admin/audit-logs`, `/admin/telegram/sync-webhook`

---

## Artisan Commands & Testing

```bash
# Run PHPUnit feature/unit test suite (configured in phpunit.xml with SQLite :memory:)
composer test
# or
php artisan test

# Purge accounts past the 30-day scheduled deletion window
php artisan users:purge-scheduled-deletions

# Telegram bot utilities
php artisan telegram:setup-webhook
php artisan telegram:poll
```
