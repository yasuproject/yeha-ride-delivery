# Yeha Ride & Delivery — Laravel API + Vue Client

White-label ride-hailing and delivery management platform for Mekelle, Tigray.
This repository contains a **Laravel 13 REST API** (project root) and the original
**Vue 3 + TypeScript + Vite** operations dashboard (`frontend/`), now wired to the
Laravel API.

## Project structure

```
.
├── app/                      # Laravel application
│   ├── Http/Controllers/Api/V1   # API controllers
│   ├── Models                    # Eloquent models (string IDs)
│   ├── Services/FareCalculator   # Distance / fare / commission rules
│   └── Support/ApiSerializer     # snake_case -> camelCase API contract
├── database/
│   ├── migrations/           # Full multi-tenant schema
│   └── seeders/              # Demo data ported from the frontend mock DB
├── routes/api.php            # /api/v1 routes
├── frontend/                 # Vue 3 SPA (talks to the Laravel API)
├── public/                   # web root: index.php + built SPA (index.html, assets/)
└── README.md
```

## Stack

- **Backend:** Laravel 13, PHP 8.3+, Laravel Sanctum (token auth), SQLite by default
- **Frontend:** Vue 3, TypeScript, Vite, Pinia, Vue Router, Tailwind CSS

## Quick start

### 1. Backend (Laravel API)

```bash
composer install
cp .env.example .env          # if .env is missing
php artisan key:generate
php artisan migrate:fresh --seed
php artisan serve --port=8000 # http://localhost:8000
```

The API is served at `http://localhost:8000/api/v1`.

### 2. Frontend (Vue SPA)

```bash
cd frontend
npm install
npm run dev                   # http://localhost:3000 (proxies /api to Laravel)
```

No frontend `.env` file is needed. The API base defaults to the relative
`/api/v1` and the mode defaults to `laravel`, so a single domain serves both
the SPA and the API. In development Vite proxies `/api` and `/sanctum` to
`http://127.0.0.1:8000` (override with `VITE_DEV_API_TARGET` if needed); in
production the SPA calls `https://ride.sebrisat.com/api/v1` on the same origin,
so no localhost URL is ever embedded in the bundle.

Optional service keys can be supplied as real `VITE_*` environment variables at
build time (no file required), e.g. `VITE_GOOGLE_MAPS_API_KEY`.

## Demo accounts

Every seeded user shares the password **`password`**. You can also use the demo
role buttons on the login screen (backed by `POST /api/v1/auth/demo-role`).

| Role              | Email                    |
| ----------------- | ------------------------ |
| Super Admin       | super@yeharide.et        |
| Company Admin     | admin@yeharide.et        |
| Dispatcher        | dispatch@yeharide.et     |
| Call Center       | callcenter@yeharide.et   |
| Finance Manager   | finance@yeharide.et      |
| Customer Support  | support@yeharide.et      |
| Auditor           | auditor@yeharide.et      |

## API overview

All protected routes require `Authorization: Bearer <token>`.
Tenant-scoped requests send `X-Tenant-ID: <companyId>` (super admins only; other
users are always scoped to their own company).

| Method | Endpoint                              | Purpose                        |
| ------ | ------------------------------------- | ------------------------------ |
| POST   | `/api/v1/auth/login`                  | Email/phone + password login   |
| POST   | `/api/v1/auth/demo-role`              | Demo role login                |
| GET    | `/api/v1/auth/me`                     | Current user                   |
| POST   | `/api/v1/auth/logout`                 | Revoke token                   |
| GET    | `/api/v1/companies`                   | List tenants                   |
| POST   | `/api/v1/companies`                   | Create tenant                  |
| PATCH  | `/api/v1/companies/{id}`              | Update branding/fare/modules   |
| PATCH  | `/api/v1/companies/{id}/status`       | Activate / suspend tenant      |
| GET    | `/api/v1/drivers`                     | List drivers (`?scope=platform`) |
| POST   | `/api/v1/drivers`                     | Create driver                  |
| PATCH  | `/api/v1/drivers/{id}/verification`   | Approve / suspend driver       |
| PATCH  | `/api/v1/drivers/{id}/availability`   | Online / busy / offline        |
| GET    | `/api/v1/passengers`                  | List passengers                |
| POST   | `/api/v1/passengers`                  | Create passenger               |
| PATCH  | `/api/v1/passengers/{id}`             | Update passenger               |
| GET    | `/api/v1/rides`                       | List rides                     |
| POST   | `/api/v1/dispatch/bookings`           | Create dispatch booking        |
| POST   | `/api/v1/dispatch/{ride}/assign`      | Assign driver                  |
| PATCH  | `/api/v1/rides/{ride}/status`         | Advance ride status            |
| GET    | `/api/v1/deliveries`                  | List deliveries                |
| POST   | `/api/v1/deliveries`                  | Create delivery                |
| PATCH  | `/api/v1/deliveries/{id}`             | Update delivery / courier      |
| GET    | `/api/v1/finance/transactions`        | Ledger                         |
| GET    | `/api/v1/wallet/payouts`              | Payout requests                |
| POST   | `/api/v1/wallet/payouts/{id}`         | Approve / reject payout        |
| POST   | `/api/v1/wallet/entries`              | Manual wallet entry            |
| GET    | `/api/v1/support`                     | Support tickets                |
| POST   | `/api/v1/support/{id}/notes`          | Add ticket note                |
| PATCH  | `/api/v1/support/{id}`                | Update ticket status           |
| GET    | `/api/v1/notifications`               | Campaigns                      |
| POST   | `/api/v1/notifications`               | Send broadcast                 |
| GET    | `/api/v1/roles`                       | Roles & permissions            |
| PATCH  | `/api/v1/roles/{key}/permissions`     | Toggle permission              |
| GET    | `/api/v1/audit-logs`                  | Audit trail                    |

## Notes on the conversion

- The Vue client already supported `VITE_API_MODE=laravel`; the Laravel API
  implements the exact endpoint + payload contract it expects.
- Responses are emitted in **camelCase** (via `App\Support\ApiSerializer`) to
  match the existing TypeScript types without touching every component.
- Multi-tenancy is enforced with `X-Tenant-ID` / the authenticated user's
  `company_id`; super admins can operate across tenants.
- Seed data is reproduced from the original `mockDatabase.ts` so dashboards and
  tables look identical to the demo.
- SQLite is the default database; switch `DB_CONNECTION` in `.env` to MySQL or
  PostgreSQL for production.

## Production deployment (https://ride.sebrisat.com)

All URLs are read from `.env` through `config('app.*')`. Never edit a source
file to change a domain.

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ride.sebrisat.com
FRONTEND_URL=https://ride.sebrisat.com
API_URL=https://ride.sebrisat.com/api/v1
CORS_ALLOWED_ORIGINS=https://ride.sebrisat.com
SANCTUM_STATEFUL_DOMAINS=ride.sebrisat.com
```

Deploy commands:

```bash
# Backend
composer install --no-dev --optimize-autoloader
php artisan config:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Frontend (builds into ../public)
# The built SPA is committed, so a plain `git pull` deploy already serves it.
# Rebuild only when frontend source changes:
cd frontend
npm ci
npm run build          # no .env needed -> VITE_API_BASE_URL=/api/v1
```

The built SPA (`public/index.html`, `public/assets`, `public/src`) is committed
so production can be updated with `git pull` alone. Run the frontend build step
only when you change Vue source, then commit the refreshed `public/` output.
A single web root serves both the SPA (`/`) and the API (`/api/v1`). Point the web
server document root at `public/`; no separate frontend server or proxy is
needed. `routes/web.php` serves `public/index.html` for the root and for
client-side routes (Vue Router history mode), while `/api` and `/sanctum`
requests are never swallowed by the fallback.

Verify the bundle contains no loopback URLs:

```bash
grep -RInE "localhost|127\.0\.0\.1" public/assets public/index.html || echo "clean"
```

## cPanel installation

### 1. Server requirements

- **PHP 8.3+** — cPanel → **MultiPHP Manager** (set the domain to PHP 8.3 or newer).
- **MySQL / MariaDB** — cPanel → **MySQL Databases**.
- **Composer** — cPanel → **Composer**, or available in Terminal.
- **Node.js 20+** — only needed if you rebuild the frontend. The built SPA is
  already committed, so a basic deploy needs no Node.

### 2. Upload or clone the project

Keep the app **outside** `public_html`:

```
/home/USERNAME/yeha-ride/api
```

Clone via cPanel **Terminal** (or SSH):

```bash
cd ~
git clone https://github.com/yasuproject/yeha-ride-delivery.git yeha-ride
cd yeha-ride
```

Or upload the `api/` folder with **File Manager** and extract it.

### 3. Point the domain at `public/`

cPanel → **Domains** → `ride.sebrisat.com` → **Manage** → **Document Root**:

```
/home/USERNAME/yeha-ride/api/public
```

Do **not** use the project root as the document root — Laravel's `index.php`
is inside `public/`. If your host won't let you change the document root,
create a subdomain (e.g. `app.sebrisat.com`) with root
`yeha-ride/api/public`, or ask support to set it.

### 4. Create `.env`

```bash
cd ~/yeha-ride/api
cp .env.example .env
```

Edit it in **File Manager** or with `nano .env`:

```dotenv
APP_NAME="Yeha Ride"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ride.sebrisat.com
FRONTEND_URL=https://ride.sebrisat.com
API_URL=https://ride.sebrisat.com/api/v1
CORS_ALLOWED_ORIGINS=https://ride.sebrisat.com
SANCTUM_STATEFUL_DOMAINS=ride.sebrisat.com

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=cpaneluser_yeha
DB_USERNAME=cpaneluser_yeha
DB_PASSWORD=your_db_password

SESSION_DRIVER=database
SESSION_DOMAIN=.sebrisat.com
SESSION_SECURE_COOKIE=true
```

Generate the app key:

```bash
php artisan key:generate
```

### 5. Install PHP dependencies

```bash
cd ~/yeha-ride/api
composer install --no-dev --optimize-autoloader
```

If Composer isn't in Terminal, use cPanel → **Composer** → *Install
dependencies*, or upload the local `vendor/` folder.

### 6. Create the database and migrate

In cPanel → **MySQL Databases**, create a database and user, then grant **All
Privileges**. Use those credentials in `.env`, then:

```bash
php artisan migrate --force
# optional demo data
php artisan db:seed --force
```

### 7. Storage link and permissions

```bash
php artisan storage:link
chmod -R u+rwX storage bootstrap/cache
```

### 8. Build the frontend (only if source changed)

The SPA (`public/index.html`, `public/assets`, `public/src`) is committed, so
you can skip this on a normal deploy. To rebuild on cPanel:

```bash
curl -o- https://raw.githubusercontent.com/nvm-sh/nvm/v0.40.1/install.sh | bash
source ~/.bashrc
nvm install --lts

cd ~/yeha-ride/api/frontend
npm ci
npm run build     # writes ../public
```

If nvm is blocked, use cPanel → **Setup Node.js App** → *Create Application*
(Node 22, application root `yeha-ride/api/frontend`), then run the activation
command cPanel gives you before `npm ci && npm run build`.

### 9. Cache configuration

```bash
cd ~/yeha-ride/api
php artisan config:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Re-run this after every `.env` change.

### 10. Enable SSL

cPanel → **SSL/TLS Status** → **Run AutoSSL** (or install a Let's Encrypt
certificate). Keep `SESSION_SECURE_COOKIE=true`.

### 11. Verify

```bash
curl -I https://ride.sebrisat.com/                  # 200 text/html (SPA)
curl -I https://ride.sebrisat.com/dashboard         # 200 text/html (SPA fallback)
curl -I https://ride.sebrisat.com/api/v1/auth/login  # JSON 405/422, not HTML
```

### 12. Update a deployment

```bash
cd ~/yeha-ride/api
git pull origin main
php artisan config:clear && php artisan config:cache
```

### Troubleshooting

| Symptom | Fix |
| --- | --- |
| 500 error | Check `storage/logs/laravel.log`; run `chmod -R u+rwX storage bootstrap/cache`. |
| `/` returns JSON instead of the app | `public/index.html` is missing — `git pull` or rebuild the SPA. |
| API returns 404 | Document root is not `public/`, or `public/.htaccess` was not uploaded. |
| `npm: command not found` | Install Node via nvm or cPanel → *Setup Node.js App*. |
| Login/cookie issues over HTTPS | Set `SESSION_SECURE_COOKIE=true` and `SESSION_DOMAIN=.sebrisat.com`. |
| CSS/JS 404 after deploy | `public/assets` wasn't updated — pull or rebuild and commit `public/`. |
