# Celios Appointments & Scheduling Engine (`celios/appointments`)

A production-hardened, industry-agnostic appointment scheduling, availability, and Google Calendar synchronization engine for **Celios CMS**, built with Laravel, Sanctum, and Filament 5.

---

## 1. Architecture Overview

```
Blade Booking Block / Web Routes / Sanctum REST API v1
                        │
                        ▼
         BookingService / AvailabilityService
      (Timezone-aware, Row-locked, Capacity & Buffers)
                        │
        ┌───────────────┼───────────────────────────────┐
        ▼               ▼                               ▼
 Appointments DB  CalendarSyncManager         Domain Events & Notifications
 (Activity Logs)  (Google OAuth / ICS)        (Mail + .ics + Filament Bell)
        │               │
        │               └─► Google Calendar API (Events, Meet, Free/Busy)
        └─► celios/crm (Non-destructive Lead Sync when CRM module enabled)
```

### Core Highlights
1. **Timezone-Aware Availability & Buffer Engine**: Evaluates staff/global weekly schedules in their configured IANA timezone, supports date-specific holiday & custom-hours overrides, buffer times before/after, group capacity (`capacity > 1`), minimum booking notice, and Google Calendar Free/Busy checks.
2. **Concurrency & Data Integrity**: Serializes concurrent bookings with row locks on both `AppointmentType` and host `User` rows to prevent cross-service double-booking, normalizes all timestamps to `app.timezone`, and guards against deleting appointment types that have existing bookings.
3. **Multi-User Google Calendar Sync**: Single Google Cloud OAuth app in `.env` with per-staff 1-click OAuth, CSRF-bound session state, cache-locked token refresh, configurable sync modes (`two_way`, `push_only`, `pull_busy_only`), automatic Google Meet creation, and token revocation on disconnect. Staff calendar views only display each user's own external Google Calendar events.
4. **Interactive Blade Page Builder Block**: Includes `AppointmentBookingBlock` (`appointment_booking_block`) with a built-in, CSP-compliant Alpine.js frontend booking widget supporting service picker, staff selection, live slot loading, dynamic custom intake fields, `.ics` download, Google/Outlook links, and in-place cancellation.
5. **Sanctum REST API (`v1`) & Public Web Endpoints**: Supports both server-rendered CSRF-protected web flows and headless Sanctum-authenticated customer & admin APIs.
6. **Domain Events & Built-in Notifications**: Dispatches `AppointmentBooked`, `AppointmentConfirmed`, `AppointmentRescheduled`, and `AppointmentCancelled`, with configurable queued customer emails (including RFC 5545 `.ics` attachments) and host email + Filament database notifications.
7. **Auditability & Permissions**: Full `AppointmentPolicy` / `AppointmentTypePolicy` enforcement across Filament actions and API endpoints, plus Spatie Activitylog auditing on `Appointment` and `AppointmentType`.
8. **Multilingual**: Translated out-of-the-box in English (`en`), Serbian (`sr`), and Italian (`it`).

---

## 2. Google Calendar Integration Setup

### Step 1: Create a Google Cloud Project & Enable Calendar API
1. Navigate to the [Google Cloud Console](https://console.cloud.google.com/).
2. Create a new project (e.g. `Celios Appointments`).
3. Go to **APIs & Services** > **Library**, search for **Google Calendar API**, and click **Enable**.

### Step 2: Configure OAuth Consent Screen
1. Go to **APIs & Services** > **OAuth consent screen**.
2. Select **External** (or **Internal** for Google Workspace).
3. Add scopes:
   - `https://www.googleapis.com/auth/calendar.events`
   - `https://www.googleapis.com/auth/calendar.readonly`
4. Publish the app to **Production** to prevent Google's 7-day Testing-mode refresh token expiry.

### Step 3: Create OAuth 2.0 Credentials
1. Go to **APIs & Services** > **Credentials** > **Create Credentials** > **OAuth client ID** (**Web application**).
2. Under **Authorized redirect URIs**, add:
   ```
   https://yourdomain.com/admin/appointments/oauth/google/callback
   ```

### Step 4: Environment Variables
```env
APPOINTMENT_CALENDAR_DRIVER=google

GOOGLE_CALENDAR_CLIENT_ID="your-client-id.apps.googleusercontent.com"
GOOGLE_CALENDAR_CLIENT_SECRET="GOCSPX-your-client-secret"
GOOGLE_CALENDAR_REDIRECT_URI="${APP_URL}/admin/appointments/oauth/google/callback"
GOOGLE_CALENDAR_AUTO_MEET=true
GOOGLE_CALENDAR_CONNECT_TIMEOUT=5
GOOGLE_CALENDAR_TIMEOUT=10

# Optional toggles
APPOINTMENTS_NOTIFICATIONS_ENABLED=true
APPOINTMENTS_API_REQUIRE_AUTH=false
```

### Step 5: Staff 1-Click Connection
- Staff members open **Appointments** > **My Schedule & Calendar** (`/admin/appointments/my-schedule`), click **Connect Google Calendar**, and choose their preferred sync mode (`two_way`, `push_only`, or `pull_busy_only`).

---

## 3. Public Web Endpoints (CSRF-Protected)

| Method | Endpoint | Rate Limit | Description |
| :--- | :--- | :--- | :--- |
| `GET` | `/appointments/{slug}/slots?date=YYYY-MM-DD[&host_user_id=ID]` | 60/min | Returns open time slots and effective timezone. |
| `POST` | `/appointments/{slug}/book` | 15/min | Submits a booking (validates & filters `intake_data` against `custom_fields`). |
| `GET` | `/appointments/{referenceCode}/invite.ics?token={manage_token}` | 30/min | Downloads RFC 5545 `.ics` file (requires valid `manage_token` or authorized user). |
| `POST` | `/appointments/{referenceCode}/cancel` | 15/min | Cancels an appointment via `manage_token` or authenticated owner. |
| `POST` | `/appointments/{referenceCode}/reschedule` | 15/min | Reschedules an appointment via `manage_token` or authenticated owner. |

---

## 4. Sanctum REST API (`v1`)

All endpoints respect the `module:appointments` guard.

### Headless Discovery & Booking
| Method | Endpoint | Auth | Description |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/v1/appointments/types` | Public | Lists active appointment types, custom fields, and eligible hosts. |
| `GET` | `/api/v1/appointments/{slug}/slots` | Public | Returns available slots for a date & optional host. |
| `POST` | `/api/v1/appointments/{slug}/book` | Optional (or Sanctum if `APPOINTMENTS_API_REQUIRE_AUTH=true`) | Creates a booking and links `customer_user_id` if authenticated. |

### Customer Self-Service (`auth:sanctum`)
| Method | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` | `/api/v1/my-appointments` | Paginated list of the authenticated user's appointments. |
| `POST` | `/api/v1/my-appointments/{referenceCode}/cancel` | Cancels the user's own appointment (enforces cutoff policy). |
| `POST` | `/api/v1/my-appointments/{referenceCode}/reschedule` | Reschedules the user's own appointment (enforces cutoff & availability). |

### Admin Management (`auth:sanctum` + `admin.access` + Policy Authorization)
| Method | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` / `POST` | `/api/v1/admin/appointments` | List/filter or create appointments. |
| `GET` / `PATCH` / `DELETE` | `/api/v1/admin/appointments/{appointment}` | Inspect, update, or delete an appointment. |
| `POST` | `/api/v1/admin/appointments/{appointment}/confirm` | Approve a pending appointment & sync to Google Calendar. |
| `POST` | `/api/v1/admin/appointments/{appointment}/cancel` | Cancel an appointment (bypasses customer cutoff). |
| `POST` | `/api/v1/admin/appointments/{appointment}/reschedule` | Reschedule an appointment (bypasses customer cutoff, validates availability). |
| `GET` / `POST` | `/api/v1/admin/appointment-types` | List or create appointment types. |
| `GET` / `PUT` / `DELETE` | `/api/v1/admin/appointment-types/{appointmentType}` | Inspect, update, or delete an unused appointment type (`409` if bookings exist). |

---

## 5. Programmatic Usage & Domain Events

```php
use Modules\Appointments\Facades\Appointments;
use Carbon\Carbon;

// Create a booking
$appointment = Appointments::createBooking([
    'appointment_type_id' => 1,
    'host_user_id' => 2,
    'customer_name' => 'Alice Johnson',
    'customer_email' => 'alice@example.com',
    'start_at' => Carbon::parse('2026-11-12 10:00:00', 'UTC'),
]);

// Confirm a pending booking
Appointments::confirmBooking($appointment, 'admin');

// Reschedule (validates availability & locking)
Appointments::rescheduleBooking($appointment, Carbon::parse('2026-11-13 14:00:00', 'UTC'), 'customer');

// Cancel (customer obeys cutoff; 'admin'/'host' can cancel anytime)
Appointments::cancelBooking($appointment, 'Client requested cancellation', 'customer');
```

### Dispatched Events
- `Modules\Appointments\Events\AppointmentBooked`
- `Modules\Appointments\Events\AppointmentConfirmed`
- `Modules\Appointments\Events\AppointmentRescheduled`
- `Modules\Appointments\Events\AppointmentCancelled`

---

## 6. Filament Admin Panel Features

- **Calendar Preview (`/admin/appointments/calendar`)**: FullCalendar view with Month, Week, Day, and List views, zoom/fullscreen controls, policy-scoped appointments, and private per-user Google Calendar overlay.
- **Appointments Management (`/admin/appointments`)**: Filterable table with `Upcoming`, `Pending Approval`, `Today`, and `All` tabs, policy-gated Confirm/Cancel actions, and direct meeting links.
- **Appointment Types (`/admin/appointment-types`)**: Multilingual titles/descriptions (using active brand locales), duration/buffers/capacity rules, pricing, location types, and dynamic custom intake fields (including select dropdown options).
- **My Schedule (`/admin/appointments/my-schedule`)**: Weekly working hours, timezone selection, date overrides (holidays or custom working hours), and Google Calendar OAuth + sync mode management.
