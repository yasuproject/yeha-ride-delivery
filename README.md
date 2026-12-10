# Yeha Ride & Delivery

White-label ride-hailing and delivery management platform (Mekelle, Tigray).

This repository is a **Laravel application** with a **Vue 3 (JavaScript) SPA** integrated via Vite. Laravel serves the API (`/api/v1`) and the SPA shell (Blade + Vite build) from the same domain.

## Stack

- **Backend:** Laravel 13, PHP 8.2+, Sanctum (token auth), MySQL
- **Frontend:** Vue 3, JavaScript (no TypeScript), Vite, Pinia, Vue Router, Vue I18n, Tailwind CSS v4
- **Realtime/Maps:** Ably (public key, optional), Google Maps (optional)

## Project Structure

```text
api/ (repo root)
├── app/                    # Laravel app (controllers, models, services)
├── config/                 # Laravel config (includes config/frontend.php)
├── database/               # migrations + seeders
├── public/                 # web root (index.php, build/, images/)
├── resources/
│   ├── css/app.css         # Tailwind v4 entry
│   ├── js/                 # Vue SPA (modular)
│   │   ├── app.js
│   │   ├── router/
│   │   ├── services/       # api.js, auth.js, realtime.js, mockDatabase.js
│   │   ├── stores/
│   │   ├── modules/        # feature modules (pages/services)
│   │   ├── components/
│   │   ├── layouts/
│   │   └── locales/
│   └── views/app.blade.php # SPA shell (injects window.config)
├── routes/                 # api.php + web.php
└── vite.config.js
```

## Production Setup (cPanel / Shared Hosting)

### 1. Server Requirements
- PHP **8.2+** (8.3+ recommended)
- MySQL / MariaDB
- Composer
- Node.js **not required** on server for normal deploys (built assets are committed in `public/build`)

### 2. Upload / Clone
Place the project outside `public_html` (recommended), e.g.

```text
/home/USERNAME/yeha-ride
```

Clone:

```bash
cd ~
git clone https://github.com/yasuproject/yeha-ride-delivery.git yeha-ride
cd yeha-ride
```

### 3. Point Domain Document Root to `public/`
In cPanel **Domains** / **Subdomains**, set document root to:

```text
/home/USERNAME/yeha-ride/public
```

Do **not** point the domain to the repository root.

### 4. Environment (`.env`)
Create `.env`:

```bash
cp .env.example .env
```

Set production values (example):

```dotenv
APP_NAME="Yeha Ride"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ride.sebrisat.com

APP_LOCALE=en
APP_FALLBACK_LOCALE=en

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=cpaneluser_yeha
DB_USERNAME=cpaneluser_yeha
DB_PASSWORD=your_db_password

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_DOMAIN=.sebrisat.com
SESSION_SECURE_COOKIE=true

CACHE_STORE=database
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local

# Frontend runtime/build config (public values only)
VITE_APP_NAME="${APP_NAME}"
VITE_API_BASE_URL=/api/v1
VITE_API_MODE=laravel
VITE_DEFAULT_LANGUAGE=en

# Google Maps (public browser key; restrict by domain)
VITE_GOOGLE_MAPS_API_KEY=
VITE_GOOGLE_MAPS_MAP_ID=DEMO_MAP_ID

# Ably Realtime (PUBLIC key only; never expose secret key)
VITE_ABLY_PUBLIC_KEY=
```

Generate app key:

```bash
php artisan key:generate
```

### 5. Install PHP Dependencies

```bash
composer install --no-dev --optimize-autoloader
```

### 6. Database Migration / Seed

```bash
php artisan migrate --force
# Optional demo data:
php artisan db:seed --force
```

### 7. Storage Link & Permissions

```bash
php artisan storage:link
chmod -R u+rwX storage bootstrap/cache
```

### 8. Cache Laravel Config (after every `.env` change)

```bash
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### 9. Frontend Assets (Normal Deploy = No Build Needed)
`public/build` is committed, so a normal cPanel deploy is:

```bash
git pull origin main
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Only rebuild frontend when you change files in `resources/js` or `resources/css`:

```bash
npm ci
npm run build
```

Then commit/push the updated `public/build` assets.

### 10. SSL
Enable AutoSSL / Let's Encrypt for the domain and keep `SESSION_SECURE_COOKIE=true` in production.

## Local Setup (XAMPP / Windows)

1. Install PHP 8.2+, Composer, Node.js, MySQL (XAMPP).
2. Create DB `yeha_ride_delivery`.
3. Configure `.env` (MySQL localhost).
4. Run:

```bash
composer install
php artisan key:generate
php artisan migrate:fresh --seed
npm install
npm run build
php artisan serve
```

App: `http://127.0.0.1:8000`

For frontend development (hot reload):

```bash
npm run dev
php artisan serve
```

## Demo Accounts

All seeded users use password: `password`

| Role | Email |
|---|---|
| Super Admin | super@yeharide.et |
| Company Admin | admin@yeharide.et |
| Dispatcher | dispatch@yeharide.et |
| Call Center | callcenter@yeharide.et |
| Finance Manager | finance@yeharide.et |
| Customer Support | support@yeharide.et |
| Auditor | auditor@yeharide.et |

## API Notes

- Base URL: `/api/v1`
- Auth: `Authorization: Bearer <token>` (Sanctum personal access token)

## Flutter driver app connection

The Flutter app in the parent directory uses this API without a separate SDK.
The shared client is `lib/core/services/api_client.dart`, and the default host is
`https://ride.sebrisat.com`.

For local development:

```powershell
flutter run --dart-define=YEHA_BASE_URL=http://127.0.0.1:8000
```

For an Android emulator:

```powershell
flutter run --dart-define=YEHA_BASE_URL=http://10.0.2.2:8000
```

For production:

```powershell
flutter build apk --release
```

The production server must expose the API at `/api/v1` and the Laravel document
root must be `api/public`. Production host and CORS/trusted-domain values must
use the same HTTPS domain.
- Tenant scoping: `X-Tenant-ID` for super-admin cross-tenant operations
- Frontend runtime config is injected by Laravel in `resources/views/app.blade.php` (`window.config`) and read by `resources/js/config/env.js`

## Troubleshooting

| Symptom | Fix |
|---|---|
| 500 error | Check `storage/logs/laravel.log`; verify permissions for `storage/` and `bootstrap/cache/` |
| White page / blank app | Ensure `public/build/manifest.json` exists and domain points to `public/` |
| Login/session issues on HTTPS | Set correct `APP_URL`, `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE=true`, then clear config cache |
| Map/Ably not working | Set `VITE_GOOGLE_MAPS_API_KEY` / `VITE_ABLY_PUBLIC_KEY` in `.env`; rebuild if not using runtime injection path |
| 404 on refresh (SPA route) | Ensure web server routes to Laravel (`public/index.php`) and `routes/web.php` fallback is active |

## Security Notes

- Do not commit `.env`
- Never expose Ably secret keys to frontend (only public key)
- Restrict Google Maps browser key by domain/referrer
