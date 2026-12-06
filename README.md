# PK Apparel stock API

The REST API behind the PK Apparel stock website (www.stock.pkapparel.com), served at `stock-api.pkapparel.com`: plain PHP 8.2+ (no framework) on MySQL.
It is a project of its own, with its own database. It shares nothing with the wholesale or retail websites or their APIs.

**Only the stock website talks to it.** The Next.js website (the `pkapparel-stock` repository) calls it from its server.
Every request except `/v1/health` needs the shared `X-Client-Key`. Account routes also need a buyer login token, admin routes a staff login token; cart routes work for guests with their cart token. Browsers never call this API directly.

The plan and the owner's decisions are in `PLAN.md` in the website repository.

## Requirements

- **PHP 8.2+** with `pdo_mysql`, `mbstring` and `gd` (listing photos, payment slips); `exif` (turns photos upright) and `intl` (web addresses for names with accents) are recommended
- **MySQL 8+ or MariaDB 10.4+**, utf8mb4
- **Composer**
- **A web server** whose document root is `public/` (Apache with `public/.htaccess`, or LiteSpeed)
  - Never point the domain at the API folder itself. As a safety net, the folder's own `.htaccess` sends every request into `public/` and turns off folder listings, and `storage/.htaccess` refuses all access.
  - Create `.env` on the server itself. Don't upload the one from your computer, `storage/logs/*`, `storage/private/*`, `public/uploads/*` (except its `.htaccess`) or `tests/`.
  - `public/uploads` and `storage/` must be writable by PHP.

## Set up locally

1. Install the dependencies: `composer install`
2. Copy `.env.example` to `.env` and fill it in (locally: `APP_ENV=local`, `APP_DEBUG=true`, `MAIL_DRIVER=log`).
3. Create the database and its user, then run `php bin/migrate.php`.
4. Serve `public/`: `php -S 127.0.0.1:8090 -t public public/index.php`
5. Check that http://127.0.0.1:8090/v1/health reports `"status":"ok"`.

## Commands

| Task | Command |
|---|---|
| Apply new database migrations | `php bin/migrate.php` |
| Admin accounts | `php bin/create-staff.php` (see [Staff accounts](#staff-accounts)) |
| Scheduled work | `php bin/cron.php`, every 15 minutes from cron (see [Scheduled work](#scheduled-work-cron)) |
| Run the tests | `composer test`: unit tests, and integration tests against the database in `DB_*` (skipped when it cannot be reached). Needs `CLIENT_KEY` set. |

**On hosting without a terminal (cPanel):**
- **New migrations:** in phpMyAdmin, open the stock database and *Import* each new file from `database/migrations`, in number order. Then record each one on the *SQL* tab, so `bin/migrate.php` never applies it twice: `INSERT IGNORE INTO schema_migrations (version) VALUES ('0001_create_staff_and_tokens');` (the file name without `.sql`). `bin/migrate.php` creates that table the first time it runs; without it, create it by hand with the statement in `src/Core/Migrator.php`.
- **Other `php bin/…` commands** can run once from *Cron Jobs*: add a job for the next minute, wait for it, then delete it. Its output is emailed to the cron email address, so a password made that way must be changed straight after logging in.

## Staff accounts

Staff log in to the website's admin panel at `/admin`. Every account can use every part of the admin (owner decision 2026-12-05: "admin only", no roles). Staff manage the accounts there (*Staff accounts*: add, rename, switch off, make a new password). The first account is made here:

```
php bin/create-staff.php --name="Your Name" --email=you@example.com
```

- A new account gets a generated password, printed once. Change it under *My account* after logging in.
- `--reset-password --email=…` gives an account a new password and logs it out everywhere.
- `--deactivate` / `--activate` switch an account off or on. A switched-off account is locked out immediately.
- `--list` shows all accounts.

## How it is built

- **Request flow:** `public/index.php` → `App\Core\App` → Router (`routes/api.php`) → middleware → controller.
  - Services are created by a small autowiring container (`App\Core\Container`).
  - Middleware: `RequireClientKey` checks the website's shared secret; `RequireStaff` and `RequireCustomer` check the logins; `IdentifyBuyer` finds the buyer or the guest's cart (cart routes).
- **Responses:**
  - success: `{"data": …, "meta": …}`
  - errors: `{"error": {"code", "message", "fields"}}`. Unexpected errors are logged with a reference and never show their details unless `APP_DEBUG=true`.
  - Input is checked with `App\Core\Validator`.
- **Units:** money in whole paisa (rupees × 100, in fields ending `_cents`), times in UTC. Dates shown to people (order numbers, receipts, the daily job) use Pakistan time (`App\Core\Format::BUSINESS_TIMEZONE`).
- **Logins** are random tokens. Only their SHA-256 hash is stored (`auth_tokens`). Login is rate-limited per visitor and per account (`rate_limits`). Staff sessions last 7 days, buyers' 30 days; switching an account off, blocking it or giving it a new password ends its sessions at once.
- **Settings** (`settings`, one JSON value per group), edited in the admin with `GET /v1/admin/settings` and `PUT /v1/admin/settings/{group}`:
  - `company` (name, legal name, address, city, post code) and `contact` (phone, WhatsApp, email) are public: `GET /v1/site` gives them to the website.
  - `stock` (the smallest order in sets, days to send a paid order, days before an unpaid order is cancelled, where and when to collect) and `stock_payment` (the bank, JazzCash and Easypaisa accounts buyers pay into) are private. The payment accounts reach a buyer only on an order with something to pay.
  - MySQL returns the keys of a JSON value in its own order, so read them by name.
- **The stock** (migration `0003_create_stock`):
  - **Departments and categories** (`stock_departments`, `stock_categories`) start as Men, Women, Boys and Jeans, Cotton pants, and are kept by staff. A department's slug is its address on the website (`/men`); it cannot take one of the website's own addresses (`StockDepartment::RESERVED`), and the home page's department (`StockDepartment::HOME`, men) cannot be deleted. A category has the details (specs) and waist sizes of one product type (`App\Models\ProductTypes`).
  - **Listings** (`stock_styles`) are sold by the set: each has one set of sizes and pieces (`set_sizes`), a price per piece, and the set's price (`set_price_cents` = pieces × piece price). Each has one colour (`stock_colors`), with its sets in stock and photos (`stock_images`). A listing is shown when it is `active` with a colour switched on.
  - When a shown listing's address changes, its old address is kept (`stock_style_redirects`) and `GET /v1/stock/redirect?path=` tells the website where it leads now.
  - **Stock changes** go through `App\Services\StockLevels` only, in a transaction that locks the colour, and each is kept in `stock_movements` with who made it, why and a note: `received`, `returned` and `cancelled` add sets, `sold` and `damaged` take them out.
  - **CSV tools:** export the stock and import counts (`/v1/admin/stock/export`, `/import`), import new listings from a template (`/import-listings`), and the stock report (each colour's stock and value, and what was sold, received and returned in the last N days).
- **Buyer accounts** (owner decisions 2026-12-05: their own accounts, shops and wholesalers):
  - Sign-up asks for the email, password, shop name, contact name, business type (retailer or wholesaler), city and phone, and the terms must be accepted. Email confirmation and password reset use single-use emailed links (`customer_tokens`, stored hashed). A reset link also confirms the address and ends the account's other sessions.
  - Buyers keep an address book of delivery addresses in Pakistan. Signup has a hidden trap field for bots and is limited to 5 accounts per visitor per hour.
- **Cart** (`/v1/stock/cart`, `App\Services\StockCartService`): one line per colour, in sets, for a buyer or a guest. A guest's first line starts a cart whose token comes back once in `meta.cart_token`; the website keeps it in a cookie and sends it as `X-Cart-Token`. At signup and login the guest cart joins the account's. A line holds at most the sets in stock; the cart says what changed (sold out, fewer left, no longer shown).
- **Orders** (`App\Services\StockOrders`, `App\Services\OrderService`):
  - `POST /v1/account/stock-orders` places the cart as an order: the buyer's email must be confirmed (403 `email_unverified`), every line must still be orderable (409 `cart_changed`), the order must reach the smallest order, and the total must be the one the buyer saw (409 `totals_changed`). The order keeps copies of its lines and of the delivery address; the cart is emptied. At most 10 orders an hour per account.
  - Delivery is `cargo` (we book the cargo to the buyer's city; the buyer pays the cargo company on arrival) or `pickup` (the buyer collects it).
  - Order numbers look like `PK-261205-482` (the date in Pakistan and three random digits).
  - While unpaid, an order has a last day to pay (`pay_by`: the day it was placed plus the days to pay, less one); the order page and the reminder email name it.
  - **Stock is not held for unpaid orders.** The sets leave the stock when staff confirm the payment (`StockOrders::deduct`) and go back if a paid order is cancelled.
  - Statuses: `awaiting_payment` → `payment_review` (the buyer reported a payment) → `confirmed` (paid, being packed) → `shipped` (sent by cargo, with the cargo company and bilty number) → `delivered`; a pickup order goes from `confirmed` to `delivered` ("collected"). `cancelled`: by the buyer while the order is unpaid and no payment is reported, or by staff until the order is sent, with a reason (a paid order's sets go back into stock).
  - Every change goes into the order's history (`order_events`) with who made it. Staff add notes the buyer never sees.
- **Payments** (`order_payments`, `App\Services\PaymentReview`):
  - The buyer pays the full amount by bank transfer, JazzCash or Easypaisa, then reports it on the order page with the transaction ID, the date, the payer's name and bank, and optionally a photo or PDF of the slip (`POST /v1/account/orders/{orderNo}/payments`, multipart). At most 10 reports an hour per account. A transaction ID can be used once. Slips are private: they are stored in `storage/private/payment-slips/` and only staff can open them (`GET /v1/admin/payments/{id}/slip`).
  - Staff check each report (`GET /v1/admin/payments`) and confirm it with the amount received (`POST /v1/admin/payments/{id}/confirm`) or reject it with a reason. When the order is paid in full (or staff confirm it anyway), its sets leave the stock and it moves to `confirmed`. Staff can also record a payment that came in some other way (`POST /v1/admin/orders/{id}/payments`).
  - Each confirmed payment gets a receipt number (`RCPT-2026-00001`, per year) and a PDF receipt (dompdf, `templates/pdf/stock-receipt.php`), emailed to the buyer and downloadable from the order page.
- **Buyers for staff:** `GET /v1/admin/customers?q=` (accounts, newest first, with their orders and their value, cancelled ones left out), `GET /v1/admin/customers/{id}` (with addresses). `PUT /v1/admin/customers/{id} {status: blocked|active, staff_notes}`: a blocked account is logged out everywhere and cannot log in; its orders stay.
- **Dashboard** (`GET /v1/admin/dashboard`): payments to check, unpaid orders, paid orders to send and those late (waiting longer than the days to send), new buyer accounts, the stock at a glance and the latest orders.
- **Database changes** are numbered SQL files in `database/migrations`.
  - Never edit one that has been applied anywhere; add a new one.
  - SQL must work on both MySQL 8 and MariaDB 10.4.

| Folder | What it contains |
|---|---|
| `public/` | `index.php` (the only entry point), `.htaccess` and `uploads/` (listing photos) |
| `src/` | `Core/`, `Controllers/` (`Admin/` for the admin panel, `Account/` for buyers), `Middleware/`, `Models/`, `Services/` |
| `routes/api.php` | every route |
| `config/app.php` | settings, read from `.env` |
| `database/migrations/` | numbered SQL files |
| `templates/` | emails and the PDF receipt |
| `bin/` | command-line scripts |
| `tests/` | PHPUnit tests |
| `storage/` | logs and private files (payment slips); must be writable and must not be web-accessible |

## Scheduled work (cron)

`php bin/cron.php` runs every 15 minutes. Once a day (Pakistan date) it:

- reminds the buyer of an unpaid order (no payment reported) once, 2 days after it was placed, with the payment details and the last day to pay;
- cancels unpaid orders with no payment reported the day after their last day to pay, and tells the buyer. The days to pay are set under Admin → Settings → Order rules (7 to start, counting the day the order was placed). Their stock was never held, so nothing changes in the stock. Orders with a payment reported or partly paid are left for staff;
- deletes guest carts untouched for 30 days, expired logins, email links that expired over 30 days ago, and rate-limit counters older than a day.

It records when it ran (`daily_job` in `settings`). Running it more often, or twice at once, does no harm. On cPanel, add it under *Cron Jobs*, every 15 minutes:

```
*/15 * * * * php /home/<account>/<api folder>/bin/cron.php
```

## Listing photos

- Staff upload them in the admin. Each is checked to be a real image (at most 10 MB and 50 megapixels), re-encoded (which removes hidden data and photo metadata), turned upright and scaled to at most 2400 px (`App\Services\ImageStore`). Photos are saved as JPEG, images with transparency as PNG.
- They are stored in `public/uploads/stock/{year}/{month}/`, and the database keeps their path, e.g. `uploads/stock/2026/12/blue-jeans-3fa2c1.jpg`. Images in page texts go to `uploads/pages/`.
- `public/uploads/.htaccess` stops anything in that folder from running as code. The website serves the photos on its own domain by passing `/uploads/*` on to this API.

## Configuration (`.env`)

`.env` holds secrets, so it is never committed. The template is `.env.example`.

- **`APP_ENV`, `APP_DEBUG`:** set `APP_DEBUG=false` in production. `APP_BASE_PATH` is only needed when the API lives in a sub-folder.
- **`CLIENT_KEY`:** a long random secret that the website sends with every request. It must equal `API_CLIENT_KEY` in the website's settings. Make one with `php -r "echo bin2hex(random_bytes(32));"`
- **`DB_*`:** the connection to the stock database.
- **`WEB_URL`:** the stock website, for the links in emails (locally: `http://localhost:3000`).
- **`MAIL_*`:** email (see below).

## Email

- **In development,** use `MAIL_DRIVER=log`: emails are written to `storage/logs/mail-YYYY-MM-DD.log` instead of being sent. The tests always do this.
- **On the hosting,** the stock emails come from **stock@pkapparel.com**, the stock's own mailbox (owner decision 2026-12-06). Create it in cPanel (*Email Accounts*) if it does not exist yet, then set `MAIL_DRIVER=smtp`, `MAIL_HOST` and `MAIL_PORT` from cPanel → Email Accounts → Connect Devices (Secure SSL/TLS settings: usually `mail.pkapparel.com`, port 465, `MAIL_ENCRYPTION=ssl`), `MAIL_USERNAME=stock@pkapparel.com` and the mailbox password in `MAIL_PASSWORD`. Shared hosting usually blocks outside mail servers such as Gmail's.
- Until `MAIL_HOST`, `MAIL_USERNAME` and `MAIL_PASSWORD` are all filled in, emails go to the mail log and a warning is logged. A failed send is logged in `storage/logs/api-<date>.log` ("Email could not be sent").
- **Emails to the buyer**, each with a link to the order's page: confirm your email address (after signup and after a change of address), reset your password; the order placed (with the payment details), payment report received, payment confirmed (with the PDF receipt) or not confirmed (with the reason), the payment reminder, sent by cargo, delivered or collected, and cancelled (by staff, by the buyer, or for no payment).
- **Emails to staff**, at the contact email (Admin → Settings), each with a link to the order in the admin: a new order, a payment reported, and an order cancelled by the buyer.
- The text version of each email keeps the addresses of its web links ("View your order (https://…)").
- The footer of every email shows the phone and email from Admin → Settings. They start as the wholesale website's number (+92 3 000-911-000, WhatsApp 923000911000) and stock@pkapparel.com.
