# Hotel Management System (HMS): QA & API Testing Guide

Welcome to the QA Testing Guide for the Hotel Management System (HMS) API. This document is written for **testers and API consumers** and explains how to test all features end-to-end against the live server without needing any backend source code knowledge.

---

## 1. Environments & Base URLs

| Item | URL | Purpose |
|---|---|---|
| **Server Root** | `https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net` | Base host |
| **API Base URL (`{{base_url}}`)** | `https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1` | Prefix for all API endpoints |
| **Health Check** | `https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/up` | Confirms the server is online (`200 OK`) |

### Required HTTP Headers
- **All JSON API requests:**
  ```http
  Accept: application/json
  Content-Type: application/json
  ```
- **Protected endpoints (requires login):**
  ```http
  Authorization: Bearer <token>
  ```
- **File upload endpoints** (`POST /auth/update-avatar`, `POST /rooms/{room}/images`, and `PUT /users/{user}` when uploading an image): send `multipart/form-data` instead of `application/json`, while keeping `Accept: application/json` and `Authorization: Bearer <token>`.

---

## 2. Quick Start for Testers (Postman or cURL)

### Option A: Using Postman
1. Import `postman/HMS-API.postman_collection.json` into Postman.
2. Create a new Postman environment (or edit the local one) with these variables:
   - `app_url`: `https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net`
   - `base_url`: `https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1`
   - `admin_email`: `manar.abdheleem.admin@hms.com`
   - `admin_password`: `A44611697Yy&`
3. Select the environment and run **Login (`POST /api-login`)** first.
4. Copy the returned `token` value into your Bearer Token authorization (or environment variable) for subsequent requests.

### Option B: Quick Verification Order
When starting a test pass from scratch, follow this order:
1. Check server health (`GET /up`).
2. Test public guest endpoints (room types, availability search, newsletter, contact form, public booking).
3. Test registration, OTP verification, login, and password reset.
4. Test the core hotel workflow as staff: create/find guest -> create reservation -> check-in -> add service charges -> issue/pay invoice -> check-out.
5. Test role-based access (`401` when logged out, `403` when a role lacks permission).

---

## 3. Test Accounts & Role Permissions

Use these pre-seeded accounts to test different permission levels:

| Role | Email | Password | What You Can Test With This Account |
|---|---|---|---|
| **Admin** | `manar.abdheleem.admin@hms.com` | `A44611697Yy&` | Full access to every endpoint: users, roles, permissions, site settings, audit logs, support, rooms, room types, reservations, stays, billing |
| **Manager** | `manar.abdheleem.manager@hms.com` | `A44611697Yy&` | Create/edit/delete rooms & room types, plus all operational endpoints (guests, reservations, stays, invoices, payments, dashboard, notifications) |
| **Receptionist** | `manar.abdheleem.receptionist@hms.com` | `A44611697Yy&` | Daily front desk operations: view rooms & room types, update room status, manage guests, create/cancel reservations, check-in/check-out, view/update invoices & payments |
| **Front Desk** | `manar.abdheleem.frontdesk@hms.com` | `A44611697Yy&` | General authenticated operational endpoints (rooms list/status, guests, reservations, stays, invoices, dashboard, notifications) |
| **Help Desk** | `helpdesk@hms.com` | `password` | Support conversations (view, create, reply, update status), newsletter subscribers list, plus general operational endpoints |

### Access Control Rules to Verify
- **Unauthenticated (no or invalid token):** Protected endpoints must return `401 Unauthorized`.
- **Admin-only endpoints (`403 Forbidden` for all other roles):**
  - `/users*`, `/roles`, `/permissions`, `/settings/site`, `/audit-logs`
- **Admin & Manager endpoints (`403 Forbidden` for Receptionist, Front Desk, Help Desk):**
  - `POST /rooms`, `GET /rooms/{room}`, `PUT /rooms/{room}`, `DELETE /rooms/{room}`
  - `POST /rooms/{room}/images`, `PATCH /rooms/{room}/images/{media}/primary`, `DELETE /rooms/{room}/images/{media}`
  - `POST /room-types`, `GET /room-types/{room_type}`, `PUT /room-types/{room_type}`, `DELETE /room-types/{room_type}`
  - *(Note: `GET /rooms`, `GET /rooms/{room}/images`, `PATCH /rooms/{room}/status`, and `GET /room-types` are open to all logged-in staff roles.)*
- **Admin & Help Desk endpoints (`403 Forbidden` for Manager, Receptionist, Front Desk):**
  - `/support/conversations*`, `GET /newsletter/subscribers`

---

## 4. Understanding Status Lifecycles & Business Rules

Before testing, keep these core state transitions and rules in mind:

### Room Statuses
- Values: `available`, `reserved`, `occupied`, `maintenance`
- When a reservation is created: room automatically changes to `reserved`.
- When a reservation is cancelled (with no other overlapping bookings): room automatically returns to `available`.
- When a guest checks in: room automatically changes to `occupied`.
- When a guest checks out: room automatically returns to `available`.
- Rooms in `maintenance` status are excluded from availability search and cannot be booked.

### Room Images & Media Rules
- Each room supports **one or more images**, stored on **Hack Club CDN** (`https://cdn.hackclub.com/...`) and tracked in the `media` table.
- **Supported formats & size:** `jpeg`, `png`, `jpg`, `webp`, up to **5 MB** (`5120` KB) per image.
- **Accepted upload fields:** send files as `multipart/form-data` using `images[]` (multiple files), `images` (single file), or `image` (single file), plus optional `is_primary` (`1`/`0` or `true`/`false`).
- **Primary image behavior:**
  - If a room has no images yet, the first uploaded image automatically becomes `is_primary: true`.
  - Passing `is_primary=1` on upload switches the room's primary image to the first image in that upload batch.
  - Deleting the current primary image automatically promotes the next remaining image (ordered by `sort_order`) to primary.
- **Atomic uploads:** All files in a request are uploaded to Hack Club CDN before saving database records; if a CDN upload fails (`502`), no partial records are stored.
- Room payloads from `GET /rooms`, `GET /rooms/{room}`, `GET /availability`, and `GET /public/availability` include `primary_image` and `images`.

### Reservation Statuses & Booking Rules
- Values: `pending`, `confirmed`, `cancelled`, `completed`
- New reservations created via API start as `confirmed`.
- **No overlapping dates:** A room cannot be double-booked on overlapping dates for active (`pending` or `confirmed`) reservations.
- **Adjacent dates are allowed:** A new reservation whose `check_in_date` equals an existing reservation's `check_out_date` is allowed (same-day turnover).
- **Cancellation rule:** `pending` and `confirmed` reservations can be cancelled; `completed` reservations cannot be cancelled (`422`).
- **Pricing formula:** `estimated_total = nights * room_type.base_rate` (minimum 1 night).

### Stay Statuses
- Values: `scheduled`, `checked_in`, `checked_out`, `cancelled`
- Only a `confirmed` reservation that does not already have a stay can be checked in.
- Checking in creates a `checked_in` stay and automatically generates a `draft` invoice.
- Only a `checked_in` stay can be checked out. Checking out marks the stay `checked_out`, marks the reservation `completed`, frees the room to `available`, and automatically marks a `draft` invoice as `issued`.

### Invoice & Payment Rules
- Invoice statuses: `draft`, `issued`, `paid`, `void`
- Payment methods: `cash`, `card`, `bank_transfer`, `other`, `stripe`, `paypal`
- **Tax calculation:** A flat **10% tax** is automatically calculated on `(room_charges + service_charges)`.
  - `total_amount = room_charges + service_charges + tax_amount`
- Adding service charges is blocked once an invoice is `paid`.
- Partial payments are allowed and keep the invoice in its current status (`draft` or `issued`). Paying the full remaining balance automatically marks the invoice `paid`.
- Payment amounts must be greater than `0` and cannot exceed the remaining balance due.

### Support Ticket Statuses
- Values: `open`, `pending`, `closed`
- New tickets start as `open`.
- Replying to a ticket logs the outbound message and sends an email to the customer, without changing the ticket `status` automatically. Use `PATCH /support/conversations/{conversation}/status` to change the status.

---

## 5. Common HTTP Status Codes & Error Formats

| Status Code | Meaning | Common Causes |
|---|---|---|
| `200 OK` | Request succeeded | Successful GET, update, check-out, payment initiation, support reply |
| `201 Created` | Resource created | Successful registration, reservation, check-in, manual payment |
| `400 Bad Request` | Invalid action or request | Wrong `current_password` on password update; invalid payment gateway |
| `401 Unauthorized` | Authentication failed | Missing/expired Bearer token, or wrong login credentials |
| `403 Forbidden` | Insufficient permissions | Role does not have access to endpoint, or inactive account on `/auth/login` |
| `404 Not Found` | Resource does not exist | Invalid ID for room, guest, reservation, stay, invoice, or conversation |
| `409 Conflict` | State conflict | Trying to verify an email that is already verified |
| `419` | Expired/invalid reset token | Invalid or expired `secret_key` on `/auth/reset-password` |
| `422 Unprocessable Entity` | Validation or business rule error | Missing/invalid fields, duplicate email, or domain errors (`room_not_available`, `reservation_conflict`, `invalid_stay_state`) |
| `502 Bad Gateway` | Upstream CDN upload failed | Missing `HACKCLUB_CDN_API_KEY` or Hack Club CDN failure on `/auth/update-avatar` or `/rooms/{room}/images` |

Example domain error response (`422`):
```json
{
  "message": "Room #1: Room is not available for the selected dates.",
  "error": "room_not_available"
}
```

---

## 6. Complete API Reference

All endpoint paths below are relative to `https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1`.

### A. Authentication, Registration & User Profile

| Method | Endpoint | Access | Parameters / Body | Expected Behavior |
|---|---|---|---|---|
| `POST` | `/api-login` | Public | `email`, `password` | Returns `token` and `user` (`200`) or `401` |
| `POST` | `/auth/login` | Public | `email`, `password` | Validates email exists (`422`), checks active status (`403`), returns `token` + `user` |
| `POST` | `/login` | Public | `email`, `password`, `remember` (optional boolean) | Session cookie login for web SPA |
| `POST` | `/auth/register` | Public | `name`, `email` (unique), `password` (min 6), `password_confirmation` | Creates `guest` account (`201`), returns `token`, emails 6-digit verification OTP |
| `POST` | `/auth/otp/verify` | Public | `email`, `otp` | Verifies account email (`200`), `409` if already verified, `422` if wrong OTP |
| `POST` | `/auth/verify-email` | Public | `email`, `otp` | Same behavior as `/auth/otp/verify` |
| `POST` | `/auth/otp/resend` | Public | `email` | Resends OTP (enforces 60s cooldown, max 5 requests before 30m block) |
| `POST` | `/auth/forget-password` | Public | `email` | Sends password reset OTP by email; always returns `200` even for unknown emails |
| `POST` | `/auth/forget-password/verify-otp` | Public | `email`, `otp` | Verifies reset OTP and returns `secret_key` (`400` if invalid) |
| `POST` | `/auth/reset-password` | Public | `email`, `secret_key`, `password` (min 6), `password_confirmation` | Updates password (`200`) or `419` if `secret_key` invalid/expired |
| `GET` | `/auth/verification/verify-token` | Public | Query: `token`, `purpose` | Verifies email link token and redirects to frontend success/failed URL |
| `GET` | `/auth/me` | Auth | None | Returns logged-in user object wrapped in `data` |
| `GET` | `/user` | Auth | None | Returns logged-in user object directly |
| `PATCH` | `/auth/update-profile` | Auth | Optional: `name`, `phone`, `address`, `password`, `password_confirmation` | Updates logged-in user profile |
| `POST` | `/auth/update-password` | Auth | `current_password`, `password` (min 6), `password_confirmation` | Updates password (`400` if `current_password` is wrong) |
| `POST` | `/auth/update-avatar` | Auth | Multipart file: `avatar` (`jpeg,png,jpg,webp`, max 5 MB) | Uploads avatar and updates user profile (`502` if CDN upload fails) |
| `POST` | `/auth/verification/send` | Auth | Optional: `purpose`, `type`, `channel` | Sends verification OTP/token for logged-in user |
| `POST` | `/auth/verification/verify-otp` | Auth | `otp`, optional `purpose` | Verifies OTP for logged-in user |
| `POST` | `/auth/logout` | Auth | None | Revokes current token and logs out |
| `POST` | `/logout` | Auth | None | Alias of `/auth/logout` |

---

### B. Public Guest APIs (No Login Required)

| Method | Endpoint | Parameters / Body | Expected Behavior |
|---|---|---|---|
| `GET` | `/public/room-types` | None | Lists all room types with descriptions, rates, and capacities |
| `GET` | `/public/availability` | Query: `check_in_date` (`>= today`), `check_out_date` (`> check_in_date`), optional `room_type_id`, `guests_count` (1 to 10) | Lists rooms available for the requested dates |
| `POST` | `/public/reservations` | `first_name`, `last_name`, `email`, `phone`, `room_id`, `check_in_date`, `check_out_date`, optional `guests_count` (1 to 10), `special_requests` | Creates/reuses guest by email, creates `confirmed` reservation (`201`), sets room to `reserved`, notifies staff |
| `POST` | `/public/support/contact` | `customer_email`, `message`, optional `customer_name`, `subject` | Creates an `open` support conversation and notifies Admin/Help Desk |
| `POST` | `/newsletter/subscribe` | `email` | Saves subscriber, sends thank-you confirmation email to `email`, notifies Admin/Help Desk (`422` if already subscribed) |

---

### C. Rooms & Room Types

| Method | Endpoint | Access | Parameters / Body | Expected Behavior |
|---|---|---|---|---|
| `GET` | `/rooms` | Auth | Query: `status` (`available`, `reserved`, `occupied`, `maintenance`), `per_page` (1 to 100, default 10) | Returns paginated rooms list including `primary_image` and `images` |
| `GET` | `/rooms/{room}/images` | Auth | None | Lists all CDN images attached to the room ordered by `sort_order` |
| `PATCH` | `/rooms/{room}/status` | Auth | `status` (`available`, `reserved`, `occupied`, `maintenance`) | Updates the room's operational status |
| `POST` | `/rooms` | Admin, Manager | `room_type_id`, `number` (unique string), `status`, optional `floor` (>= 0), `notes` | Creates a new room |
| `GET` | `/rooms/{room}` | Admin, Manager | None | Returns single room details including `primary_image` and `images` |
| `PUT` | `/rooms/{room}` | Admin, Manager | Optional: `room_type_id`, `number`, `floor`, `status`, `notes` | Updates room details |
| `DELETE` | `/rooms/{room}` | Admin, Manager | None | Deletes room |
| `POST` | `/rooms/{room}/images` | Admin, Manager | Multipart files: `images[]` (1+ files) or `image`/`images` (single file), `jpeg,png,jpg,webp`, max 5 MB each; optional `is_primary` boolean | Uploads image(s) to Hack Club CDN and returns updated room (`201`, or `502` on CDN error) |
| `PATCH` | `/rooms/{room}/images/{media}/primary` | Admin, Manager | None | Marks the specified room image (`{media}`) as `primary_image` (`200`) |
| `DELETE` | `/rooms/{room}/images/{media}` | Admin, Manager | None | Removes the image from the room and promotes next image if it was primary (`200`) |
| `GET` | `/room-types` | Auth | None | Lists all room types with `rooms_count` |
| `POST` | `/room-types` | Admin, Manager | `name`, `base_rate` (>= 0), `capacity` (>= 1), optional `description` | Creates a new room type |
| `GET` | `/room-types/{room_type}` | Admin, Manager | None | Returns single room type details |
| `PUT` | `/room-types/{room_type}` | Admin, Manager | Optional: `name`, `description`, `base_rate`, `capacity` | Updates room type |
| `DELETE` | `/room-types/{room_type}` | Admin, Manager | None | Deletes room type |

---

### D. Guests, Reservations & Stays

| Method | Endpoint | Access | Parameters / Body | Expected Behavior |
|---|---|---|---|---|
| `GET` | `/guests` | Auth | Query: `q` (searches first name, last name, email, phone) | Paginated guests sorted by name |
| `POST` | `/guests` | Auth | `first_name`, `last_name`, `email` (unique), optional `phone`, `document_number`, `notes` | Creates a guest profile |
| `GET` | `/guests/{guest}` | Auth | None | Returns single guest details |
| `PUT` / `PATCH` | `/guests/{guest}` | Auth | Optional: `first_name`, `last_name`, `email`, `phone`, `document_number`, `notes` | Updates guest details |
| `GET` | `/availability` | Auth | Query: `check_in_date`, `check_out_date`, optional `room_type_id`, `guests_count` | Returns available rooms for date range |
| `GET` | `/reservations` | Auth | None | Paginated reservations (newest first) |
| `GET` | `/reservations/{reservation}` | Auth | None | Returns single reservation details |
| `POST` | `/reservations` | Auth | `room_id`, `guest_id`, `check_in_date` (`>= today`), `check_out_date` (`> check_in_date`), optional `guests_count`, `special_requests` | Creates `confirmed` reservation (`201`), marks room `reserved`, notifies staff |
| `POST` | `/reservations/{reservation}/cancel` | Auth | None | Cancels reservation and frees room if no other overlap (`422` if `completed`) |
| `POST` | `/reservations/{reservation}/check-in` | Auth | None | Checks in `confirmed` reservation (`201`), marks room `occupied`, generates `draft` invoice |
| `GET` | `/stays` | Auth | None | Paginated stays (newest first) |
| `GET` | `/stays/{stay}` | Auth | None | Returns single stay details |
| `POST` | `/stays/{stay}/check-out` | Auth | None | Checks out `checked_in` stay (`200`), sets reservation `completed`, room `available`, `draft` invoice `issued` |

---

### E. Invoices & Payments

| Method | Endpoint | Access | Parameters / Body | Expected Behavior |
|---|---|---|---|---|
| `GET` | `/invoices` | Auth | None | Paginated invoices list |
| `GET` | `/invoices/{invoice}` | Auth | None | Full invoice details including line items and payments |
| `POST` | `/invoices/{invoice}/services` | Auth | `description`, `unit_price` (>= 0), optional `quantity` (>= 1, default 1), `type` (default `service`) | Adds line item and recalculates `service_charges`, 10% `tax_amount`, and `total_amount` |
| `POST` | `/invoices/{invoice}/issue` | Auth | None | Transitions invoice status to `issued` and sets `issued_at` |
| `POST` | `/invoices/{invoice}/payments` | Auth | `amount` (>= 0.01, <= balance due), `method` (`cash`, `card`, `bank_transfer`, `other`, `stripe`, `paypal`), optional `transaction_reference` | Records manual payment (`201`); marks invoice `paid` when fully settled |
| `POST` | `/payments/{invoice}/initiate` | Auth | `gateway` (`stripe` or `paypal`), optional `amount` (>= 0.01, <= balance due) | Initiates online checkout session; returns `redirect_url` and `session_id` |
| `POST` | `/webhooks/stripe` | Public (Webhook) | Raw Stripe JSON payload + `stripe-signature` header | Processes Stripe webhook (`200` on valid signature, `400` on error) |
| `POST` | `/webhooks/paypal` | Public (Webhook) | PayPal webhook JSON payload + PayPal verification headers | Processes PayPal webhook (`200` on valid request, `400` on error) |

---

### F. Support Desk, Notifications, Newsletter & Dashboard

| Method | Endpoint | Access | Parameters / Body | Expected Behavior |
|---|---|---|---|---|
| `GET` | `/support/conversations` | Admin, Help Desk | Query: `status` (`open`, `pending`, `closed`), `q`, `per_page` (1 to 100) | Paginated support conversations |
| `POST` | `/support/conversations` | Admin, Help Desk | `customer_email`, `message`, optional `customer_name`, `subject` | Creates an `open` support ticket |
| `GET` | `/support/conversations/{conversation}` | Admin, Help Desk | None | Conversation details with chronological message thread |
| `POST` | `/support/conversations/{conversation}/reply` | Admin, Help Desk | `message`, optional `to_email`, `subject` | Saves outbound reply and emails customer |
| `PATCH` | `/support/conversations/{conversation}/status` | Admin, Help Desk | `status` (`open`, `pending`, `closed`) | Updates ticket status |
| `GET` | `/newsletter/subscribers` | Admin, Help Desk | Query: `q`, `per_page` (1 to 100) | Paginated newsletter subscribers |
| `GET` | `/notifications` | Auth | None | Up to 50 recent notifications plus `unread_count` |
| `POST` | `/notifications/{id}/read` | Auth | None | Marks one notification as read |
| `POST` | `/notifications/read-all` | Auth | None | Marks all unread notifications as read |
| `GET` | `/dashboard/stats` | Auth | None | Returns room/guest/booking totals, room status counts, recent bookings, and revenue chart data |

---

### G. Admin Management (Admin Role Only)

| Method | Endpoint | Parameters / Body | Expected Behavior |
|---|---|---|---|
| `GET` | `/settings/site` | None | Returns current site, support, and newsletter configuration |
| `PUT` | `/settings/site` | `name` (required), optional `title`, `description`, `tagline`, `seo_keywords`, `logo_url`, `favicon_url`, `owner_name`, `owner_email`, `owner_phone`, `support_email`, `support_phone`, `support_hours`, `support_url`, `newsletter_enabled`, `newsletter_from_name`, `newsletter_from_email`, `newsletter_reply_to_email`, `newsletter_footer_text`, `newsletter_manage_url` | Updates site settings |
| `GET` | `/users` | Query: `per_page` (default 25) | Lists users with their roles and permissions |
| `POST` | `/users` | `name`, `email` (unique), `password` (min 8), `roles` (array of valid role names) | Creates a user account |
| `PUT` | `/users/{user}` | Optional: `name`, `email`, `roles` (array), `image` (file: `jpeg,png,jpg,webp`, max 5 MB) | Updates user details, roles, or avatar |
| `DELETE` | `/users/{user}` | None | Deletes user |
| `PUT` | `/users/{user}/roles` | `roles` (array of valid role names) | Replaces user's roles |
| `PUT` | `/users/{user}/permissions` | `permissions` (array of valid permission names) | Replaces user's direct permissions |
| `GET` | `/roles` | None | Lists all defined roles |
| `GET` | `/permissions` | None | Lists all defined permissions |
| `GET` | `/audit-logs` | Query: `search`, `from`, `to`, `per_page` | Returns paginated audit log entries |

---

## 7. Step-by-Step End-to-End Test Scenarios

### Scenario 1: Server Health & Staff Login
```bash
# 1. Verify server is reachable
curl -i https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/up

# 2. Login as Admin to get Bearer token
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/api-login \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"email":"manar.abdheleem.admin@hms.com","password":"A44611697Yy&"}'
```
**Expected response (`200 OK`):**
```json
{
  "success": true,
  "message": "Login successful",
  "token": "1|xxxxxxxxxxxxxxxxxxxx",
  "user": {
    "id": 5,
    "name": "Manar Abdheleem (Admin)",
    "email": "manar.abdheleem.admin@hms.com",
    "role": "admin"
  }
}
```
**Negative check:** Retry with a wrong password and confirm `401 Unauthorized` is returned.

---

### Scenario 2: User Self-Registration, OTP Verification & Password Reset
Use a real email inbox you can open so you can retrieve the 6-digit OTP codes.

```bash
# 1. Register a new account
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/auth/register \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "QA Guest User",
    "email": "your-real-email@example.com",
    "password": "Password123!",
    "password_confirmation": "Password123!"
  }'

# 2. Verify email using the 6-digit OTP received in your inbox
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/auth/otp/verify \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"email":"your-real-email@example.com","otp":"123456"}'
```
**What to verify:**
- Registration returns `201` and does **not** expose the OTP in the API response.
- Submitting the wrong OTP returns `422`.
- Calling `/auth/otp/verify` again after already verifying returns `409`.
- Calling `/auth/otp/resend` immediately triggers a 60-second cooldown error (`422`).

**Password reset check:**
1. Call `POST /auth/forget-password` with `{"email":"your-real-email@example.com"}` (also test a non-existent email and confirm both return `200` with the same generic message).
2. Read the OTP from your email and call `POST /auth/forget-password/verify-otp` with `email` and `otp` to get `secret_key`.
3. Call `POST /auth/reset-password` with `email`, `secret_key`, `password`, and `password_confirmation`, then log in with the new password.

---

### Scenario 3: Public Availability Search, Booking & Double-Booking Prevention
```bash
# 1. Browse room types
curl -s https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/public/room-types \
  -H "Accept: application/json"

# 2. Search availability for future dates
curl -s "https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/public/availability?check_in_date=2027-02-01&check_out_date=2027-02-04&guests_count=2" \
  -H "Accept: application/json"

# 3. Book one of the returned rooms (replace ROOM_ID)
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/public/reservations \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "first_name": "Test",
    "last_name": "Visitor",
    "email": "visitor.test@example.com",
    "phone": "+15550001111",
    "room_id": <ROOM_ID>,
    "check_in_date": "2027-02-01",
    "check_out_date": "2027-02-04",
    "guests_count": 2,
    "special_requests": "High floor if available"
  }'
```
**What to verify:**
1. Booking returns `201 Created`, `status: "confirmed"`, and `estimated_total` equals `3 * base_rate`.
2. Re-running step 2 for `2027-02-01` to `2027-02-04` no longer lists that room.
3. Attempting to book overlapping dates (`2027-02-02` to `2027-02-03`) for the same room returns `422` with `"error": "room_not_available"`.
4. Booking **adjacent** dates (`2027-02-04` to `2027-02-06`) for the same room **succeeds** (`201 Created`).
5. Attempting to book a room in `maintenance` status (Room `104`) returns `422` with `"error": "room_not_available"`.

---

### Scenario 4: Full Hotel Operations Lifecycle (Check-In -> Services -> Payment -> Check-Out)
Use a staff Bearer token (`admin`, `manager`, or `receptionist`).

```bash
# 1. Check in the confirmed reservation (use reservation ID from Scenario 3)
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/reservations/<RESERVATION_ID>/check-in \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <TOKEN>"
```
- **Verify:** `201 Created`, stay `status` is `"checked_in"`, and `data.invoice.id` is created with `status: "draft"`.
- **Negative check:** Calling check-in a second time on the same reservation returns `422` (`"error": "invalid_stay_state"`).

```bash
# 2. Add a service charge to the invoice
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/invoices/<INVOICE_ID>/services \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <TOKEN>" \
  -d '{"description":"Room Service Dinner","unit_price":50.00,"quantity":2,"type":"service"}'
```
- **Verify:** `200 OK`, `service_charges` becomes `100.00`, `tax_amount` equals `10%` of `(room_charges + service_charges)`, and `total_amount` equals `room_charges + service_charges + tax_amount`.

```bash
# 3. Record a partial payment first (e.g., 50.00), then inspect invoice
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/invoices/<INVOICE_ID>/payments \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <TOKEN>" \
  -d '{"amount": 50.00, "method": "cash", "transaction_reference": "CASH-PARTIAL-01"}'

# 4. Record remaining balance to settle invoice
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/invoices/<INVOICE_ID>/payments \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <TOKEN>" \
  -d '{"amount": <REMAINING_BALANCE>, "method": "card", "transaction_reference": "CARD-FINAL-01"}'
```
- **Verify:**
  - After partial payment: `amount_paid` increases and invoice is not yet `paid`.
  - After paying remaining balance: invoice `status` becomes `"paid"`.
  - Trying to add another service charge after `status == "paid"` fails.
  - Trying to pay `amount` greater than the balance due fails.

```bash
# 5. Check out the stay
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/stays/<STAY_ID>/check-out \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <TOKEN>"
```
- **Verify:** `200 OK`, stay `status` becomes `"checked_out"`, reservation becomes `"completed"`, and room status returns to `"available"`.
- **Negative check:** Calling check-out again returns `422` (`"error": "invalid_stay_state"`), and attempting to cancel the completed reservation returns `422` (`"error": "reservation_conflict"`).

---

### Scenario 5: Support Ticket, Admin Reply & Newsletter Confirmation Emails
Use a real email address you can open for `customer_email` and newsletter `email`.

```bash
# 1. Guest submits a support contact ticket
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/public/support/contact \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "customer_name": "QA Tester",
    "customer_email": "your-real-email@example.com",
    "subject": "Airport Pickup Inquiry",
    "message": "Can I arrange an airport pickup for tomorrow?"
  }'

# 2. Help Desk or Admin views the ticket and replies
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/support/conversations/<CONVERSATION_ID>/reply \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <ADMIN_OR_HELP_DESK_TOKEN>" \
  -d '{"message": "Yes, our chauffeur service is available 24/7. What is your flight number?"}'

# 3. Update ticket status to closed
curl -s -X PATCH https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/support/conversations/<CONVERSATION_ID>/status \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <ADMIN_OR_HELP_DESK_TOKEN>" \
  -d '{"status": "closed"}'

# 4. Subscribe to newsletter
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/newsletter/subscribe \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"email": "your-real-email@example.com"}'
```
**What to verify:**
- Customer receives the support reply email (containing ticket number, reply body, and message history) at `your-real-email@example.com`.
- Staff (`admin` / `help_desk`) receives an in-app notification in `GET /notifications` for both the new support ticket and the new newsletter subscriber.
- Newsletter subscriber receives the thank-you confirmation email at `your-real-email@example.com`.
- Submitting the same newsletter email a second time returns `422`.

---

### Scenario 6: Room Images Upload (Hack Club CDN), Primary Switching & Deletion
Use an **Admin** or **Manager** Bearer token (`HACKCLUB_CDN_API_KEY` must be configured on the server).

```bash
# 1. Upload multiple images to Room #1 (multipart/form-data)
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/rooms/1/images \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <ADMIN_OR_MANAGER_TOKEN>" \
  -F "images[]=@/path/to/room-front.jpg" \
  -F "images[]=@/path/to/room-bath.png" \
  -F "is_primary=1"

# 2. Append a single additional image to Room #1
curl -s -X POST https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/rooms/1/images \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <ADMIN_OR_MANAGER_TOKEN>" \
  -F "image=@/path/to/room-balcony.webp"

# 3. List all images for Room #1 (open to any authenticated staff user)
curl -s https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/rooms/1/images \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <TOKEN>"

# 4. Switch primary image to another uploaded image ID (replace <MEDIA_ID>)
curl -s -X PATCH https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/rooms/1/images/<MEDIA_ID>/primary \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <ADMIN_OR_MANAGER_TOKEN>"

# 5. Delete an image from Room #1 (replace <MEDIA_ID>)
curl -s -X DELETE https://hms-gtdueegtfzbqdkay.polandcentral-01.azurewebsites.net/api/v1/rooms/1/images/<MEDIA_ID> \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <ADMIN_OR_MANAGER_TOKEN>"
```
**Expected upload response (`201 Created`):**
```json
{
  "success": true,
  "message": "Room images uploaded successfully.",
  "data": {
    "id": 1,
    "number": "101",
    "floor": 1,
    "status": "available",
    "notes": null,
    "primary_image": "https://cdn.hackclub.com/.../room-front.jpg",
    "images": [
      {
        "id": 12,
        "url": "https://cdn.hackclub.com/.../room-front.jpg",
        "original_name": "room-front.jpg",
        "mime_type": "image/jpeg",
        "size": 145230,
        "sort_order": 1,
        "is_primary": true
      },
      {
        "id": 13,
        "url": "https://cdn.hackclub.com/.../room-bath.png",
        "original_name": "room-bath.png",
        "mime_type": "image/png",
        "size": 210450,
        "sort_order": 2,
        "is_primary": false
      }
    ]
  }
}
```
**What to verify:**
- All uploaded `url` values start with `https://cdn.hackclub.com/`.
- `GET /rooms`, `GET /rooms/1`, and `GET /public/availability` include `primary_image` and `images` for Room #1.
- Calling `POST /rooms/1/images`, `PATCH /rooms/1/images/{media}/primary`, or `DELETE /rooms/1/images/{media}` with a Receptionist/Front Desk token returns `403 Forbidden`.
- Uploading a non-image file (e.g., `.txt` or `.pdf`) or a file larger than 5 MB returns `422 Unprocessable Entity`.
- Deleting the active `primary_image` automatically promotes the next remaining image to `is_primary: true`.

---

## 8. Pre-Seeded Reference Data

If you are testing on a freshly seeded database, these records exist out of the box:

### Room Types & Rooms
| Room Type | Rate / Night | Capacity | Rooms (Initial Status) |
|---|---|---|---|
| **Standard Queen** | `$89.00` | `2` | `101` (`available`), `102` (`available`), `103` (`occupied`), `104` (`maintenance`), `105` (`available`) |
| **Deluxe King Oceanfront** | `$149.00` | `2` | `201` (`available`), `202` (`occupied`), `203` (`reserved`), `204` (`available`), `205` (`occupied`) |
| **Executive Family Suite** | `$249.00` | `4` | `301` (`available`), `302` (`occupied`), `303` (`reserved`), `304` (`available`) |
| **Presidential Royal Suite** | `$499.00` | `6` | `401` (`available`), `402` (`occupied`) |

### Sample Reservations, Stays & Invoices
| Reference | Guest | Room | Reservation Status | Stay Status | Invoice & Status |
|---|---|---|---|---|---|
| `RES-2026-001` | Sarah Jenkins | `202` | `completed` | `checked_out` | `INV-2026-001` (`paid`, `$738.10`) |
| `RES-2026-002` | Michael Chen | `302` | `confirmed` | `checked_in` | `INV-2026-002` (`issued`, `$1227.60`, `$500.00` paid) |
| `RES-2026-003` | Emma Watson | `103` | `confirmed` | `checked_in` | `INV-2026-004` (`draft`, `$223.30`, `$0.00` paid) |
| `RES-2026-004` | Alexander Wright | `402` | `confirmed` | `checked_in` | `INV-2026-003` (`paid`, `$3568.40`) |
| `RES-2026-005` | Olivia Taylor | `205` | `confirmed` | `checked_in` | None |
| `RES-2026-006` | David Miller | `203` | `confirmed` | `scheduled` | None |
| `RES-2026-007` | Sophia Garcia | `303` | `pending` | `scheduled` | None |
| `RES-2026-008` | Daniel Lee | `101` | `cancelled` | `cancelled` | None |

---

## 9. Known Behaviors & Testing Notes

Keep these expected behaviors in mind during QA so you do not misclassify them or get blocked:

1. **Guest deletion is not supported:** Calling `DELETE /api/v1/guests/{guest}` will return an error because guest deletion is not implemented.
2. **Dashboard revenue numbers are sample data:** In `GET /api/v1/dashboard/stats`, counts for rooms, guests, bookings, and room statuses reflect live database data, whereas `revenue_today` and `revenue_chart` currently return randomized sample figures.
3. **Seeded emails use `@example.com`:** Pre-seeded guests and support tickets use `@example.com` addresses. Always create a new ticket, user, or newsletter entry with a real email inbox when verifying email delivery.
4. **Users created via `POST /api/v1/users`:** Newly created users via the admin user-creation endpoint may receive `403 Forbidden` on role-restricted endpoints (`admin`, `manager`, `help_desk`) unless their account's primary role field matches.
5. **Online payment initiation (`POST /payments/{invoice}/initiate`):** Requires valid Stripe or PayPal sandbox credentials configured on the server; otherwise, initiating an online payment will fail.
6. **Avatar & Room Image Uploads (`POST /auth/update-avatar`, `POST /rooms/{room}/images`):** Require `HACKCLUB_CDN_API_KEY` configured on the server; if missing or Hack Club CDN is unreachable, uploads return `502 Bad Gateway` and no database records are created.

---

## 10. QA Sign-Off Checklist

- [ ] Server health check (`/up`) returns `200 OK`
- [ ] Login (`/api-login`), invalid password (`401`), and logout work
- [ ] Self-registration + email OTP verification + forgot-password reset flow work
- [ ] Role access control returns `401` (unauthenticated) and `403` (unauthorized roles) correctly
- [ ] Public room types, availability search, and public reservation work
- [ ] Overlap booking fails (`422`), maintenance room fails (`422`), adjacent dates succeed (`201`)
- [ ] Manager/Admin can create, update, and delete rooms and room types
- [ ] Manager/Admin can upload one or more room images to Hack Club CDN, switch `primary_image`, and delete images (`403` for non-admin/manager roles)
- [ ] Check-in creates stay + draft invoice; adding service charges recalculates 10% tax accurately
- [ ] Partial payment and full payment update invoice balance and mark invoice `paid`
- [ ] Check-out completes reservation, frees room to `available`, and issues draft invoice
- [ ] Public contact ticket + Help Desk/Admin reply sends email to customer
- [ ] Newsletter subscription saves email, rejects duplicates (`422`), and sends thank-you confirmation email
- [ ] Notifications list, mark-read, mark-all-read, site settings, and audit logs work for authorized roles
