# Hotel Management System Backend Guide

This guide describes the Laravel backend in this repository, how to run it locally, and how to exercise its API.

## What this project is

This repository contains the server-side application for a Hotel Management System (HMS). It provides a JSON API for guest-facing and staff/admin applications. It is not the complete guest or admin frontend.

The main hotel workflows supported by the API are:

- Publishing room types and searching room availability.
- Creating and managing guests, reservations, and stays.
- Checking guests in and out.
- Issuing invoices, adding service charges, recording payments, and initiating payment gateway flows.
- Managing hotel rooms, notifications, support conversations, and newsletter subscriptions.
- Managing staff users, roles, permissions, site settings, and audit logs.

The project also contains additional domain code for reviews, chat, media, social features, interactions, and payment wallets. Which endpoints are active depends on route registration; use `php artisan route:list --path=api` to see the routes available in your checkout.

## Technology

- **PHP:** 8.3 or later, as specified by `composer.json`.
- **Framework:** Laravel 13.
- **Database:** MySQL-compatible database for local application data. PHPUnit is configured to use an in-memory SQLite database.
- **Authentication:** Laravel Sanctum, supporting API tokens and stateful SPA sessions.
- **Registration OTPs:** stored as hashes in the configured cache store; `.env.example` uses Redis.
- **Authorization:** Role checks using Spatie Laravel Permission and the project's `role` middleware.
- **Payments:** Stripe and PayPal packages are included. Gateway credentials and webhooks must be configured before using real payment flows.
- **Avatar storage:** user profile photos are uploaded to Hack Club CDN; the API key is read from `HACKCLUB_CDN_API_KEY`.
- **Frontend assets:** Vite, Tailwind CSS, and Blade assets. These are separate from running the JSON API.
- **Tests:** PHPUnit via Laravel's `php artisan test`.

## Project layout

| Path | Purpose |
|---|---|
| `app/Modules/` | Domain-oriented code, including Auth, Room, Guest, Reservation, Stay, Billing, Payment, and Notification. Other modules are also present. |
| `app/Http/Controllers/Api/` | Shared API controllers for features such as support, settings, dashboard, and user administration. |
| `app/Models/` | Shared Eloquent models, including users, rooms, settings, and support records. |
| `app/Services/` | Shared application services. |
| `app/Http/Middleware/` | HTTP middleware, including role authorization. |
| `routes/api.php` | Main versioned API routes, under `/api/v1`. |
| `app/Modules/*/Routes/` | Routes owned by modules; module providers may register these separately. |
| `database/migrations/` and `app/Modules/*/Database/Migrations/` | Database schema changes. |
| `database/seeders/` | Demo and initial data, including roles, users, rooms, and reservations. |
| `tests/` | Unit and feature tests. |
| `postman/` | Postman collection and local/hosted environments for API testing. |
| `resources/` | Blade views and frontend CSS/JavaScript assets. |

Typical request flow: a route matches the request, middleware checks authentication and (where configured) roles, a controller handles the HTTP request, and domain services/repositories/models perform application and database work. The response is JSON.

## Local setup

### Requirements

Install PHP 8.3+, Composer, a running MySQL-compatible database, and Redis. Node.js/npm are only needed if you want to build or serve the frontend assets.

### Configure and start

From the backend directory:

```bash
composer install
cp .env.example .env
```

Edit `.env` and set at least the database connection values (`DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`). Create the configured database if it does not already exist, and ensure Redis is running at the configured `REDIS_HOST` and `REDIS_PORT`. Registration OTPs use the cache store selected by `VERIFICATION_CACHE_STORE` (Redis by default). Then run:

```bash
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

The API is normally served at `http://127.0.0.1:8000`. Its main versioned routes begin at `http://127.0.0.1:8000/api/v1`.

The seeders create demo data and staff accounts. Check `database/seeders/` for the exact accounts and roles in this checkout; treat seeded credentials as local-only, and never deploy them unchanged.

### Optional frontend assets and queue worker

If you are working on the bundled Blade/Vite assets, install Node dependencies and start Vite:

```bash
npm install
npm run dev
```

The default queue connection in `.env.example` is the database queue. To process queued jobs during development, run this in another terminal:

```bash
php artisan queue:work
```

## Using the API

### Postman

Import these files into Postman:

- Collection: `postman/HMS-API.postman_collection.json`
- Local environment: `postman/HMS-Local.postman_environment.json`

Select the local environment and set `base_url` to `http://localhost:8000/api/v1`. The collection groups requests for authentication, public APIs, rooms, guests, reservations, stays, billing, support, settings, newsletter, and notifications. Some requests depend on seeded records; update the environment's record IDs and dates to match your local database.

### Authentication

For a bearer token, send a JSON request to:

```http
POST /api/v1/api-login
Content-Type: application/json

{"email":"your-user@example.com","password":"your-password"}
```

Use the returned token on protected API requests:

```http
Authorization: Bearer <token>
Accept: application/json
```

The auth module also provides routes under `/api/v1/auth`, including registration and login. Registration sends an email-verification OTP; submit the email and code to `POST /api/v1/auth/otp/verify`. The OTP is not returned by the API. It is cached as a hash and expires according to `verification.otp.expires_in`.

The password recovery flow uses these endpoints:

1. `POST /api/v1/auth/forget-password` with `{"email":"..."}` to request a reset code.
2. `POST /api/v1/auth/forget-password/verify-otp` with the email and emailed OTP to receive a short-lived `secret_key`.
3. `POST /api/v1/auth/reset-password` with the email, `secret_key`, `password`, and `password_confirmation`.

The forgot-password response is intentionally the same whether or not an account exists, and the OTP is sent by email rather than returned in the response. The auth module also provides routes under `/api/v1/auth`, including registration and login. The `/api/v1/login` endpoint is session-oriented for a stateful SPA. For browser-based SPA authentication, configure the frontend origin, `SANCTUM_STATEFUL_DOMAINS`, and session/cookie settings in `.env` to match the frontend host.

### Common endpoints

All paths below are relative to `/api/v1`.

| Purpose | Example endpoint | Access |
|---|---|---|
| Browse public room types | `GET /public/room-types` | Public |
| Search public availability | `GET /public/availability` | Public |
| Create a public reservation | `POST /public/reservations` | Public |
| Send a support contact message | `POST /public/support/contact` | Public |
| Log in for an API token | `POST /api-login` | Public |
| List rooms and room types | `GET /rooms`, `GET /room-types` | Authenticated |
| Manage guests, reservations, stays, and invoices | `/guests`, `/reservations`, `/stays`, `/invoices` | Authenticated |
| Manage users and roles | `/users`, `/roles`, `/permissions` | Admin-restricted |
| Manage site settings | `/settings/site` | Admin-restricted |
| Access support conversations | `/support/conversations` | Admin/help-desk-restricted |

Exact HTTP methods, request fields, response formats, and middleware vary by endpoint. Inspect `routes/api.php`, the module route files, or run:

```bash
php artisan route:list --path=api
```

Selected room and user-management actions require admin/manager roles, and support/admin routes have their own role restrictions. Do not assume every authenticated user can perform every operation.

### Reservations, stays, and payments

A common operational flow is to search availability, create a reservation, check the guest in to create/manage a stay, then check out and settle the invoice. The collection includes workflow examples; use actual IDs returned by the API rather than assuming demo IDs.

Payment initiation and webhook endpoints require the applicable gateway configuration. Set test credentials in local `.env` and follow the gateway's webhook setup instructions before testing callbacks. Do not commit credentials or use live payment keys for local tests.

## Tests and useful commands

Run the test suite:

```bash
php artisan test
```

Inspect registered API routes:

```bash
php artisan route:list --path=api
```

Other useful Laravel commands:

```bash
php artisan migrate:status
php artisan db:seed
php artisan queue:work
```

The test configuration uses SQLite in memory, so a separate test database is not normally required.

## Configuration and deployment notes

- `.env.example` is a template; keep real secrets in an untracked `.env` or your deployment secret manager.
- Configure mail credentials if you need verification or support emails. The example uses the `log` mailer for development.
- Configure Stripe/PayPal credentials and webhook secrets before enabling payment processing.
- Set `HACKCLUB_CDN_API_KEY` in `.env` to enable avatar uploads through Hack Club CDN. Create the key at [Hack Club CDN API Keys](https://cdn.hackclub.com/api_keys); never commit it. The API stores only the returned CDN URL in the user's avatar field.
- `APP_DEBUG` should be disabled in production, and seeded demo accounts should not be used there.
- Configure `APP_URL`, frontend/CORS origins, Sanctum stateful domains, database, cache, sessions, and queue settings for the deployment environment.
- Run `php artisan route:list --path=api` and review `routes/api.php` and module providers before relying on any particular endpoint in a deployment.

To upload an avatar, authenticate and send a multipart request to `POST /api/v1/auth/update-avatar` with the image in the `avatar` field. Admin user updates also accept an `image` file at `PUT /api/v1/users/{user}`.

```bash
curl -X POST http://localhost:8000/api/v1/auth/update-avatar \
  -H "Authorization: Bearer <sanctum-token>" \
  -H "Accept: application/json" \
  -F "avatar=@photo.jpg"
```

The backend sends the image to Hack Club CDN using the server-side `HACKCLUB_CDN_API_KEY` and saves the returned CDN URL on the user profile. The key must never be sent by the frontend.

## Source of truth

`composer.json`, `.env.example`, route files, and the code itself describe the current project configuration. If older setup notes elsewhere disagree, prefer these files and confirm active endpoints with `php artisan route:list --path=api`.
