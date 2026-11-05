# Celios Appointments & Scheduling Engine (`celios/appointments`)

A modern, abstract, and extensible appointment scheduling and calendar synchronization engine for **Celios CMS**, built with Laravel and Filament.

---

## 1. Architecture Overview

`celios/appointments` is designed as a standalone, domain-driven package following Celios's modular architecture:

```
Public Booking Page / Block / API
              │
              ▼
   BookingService / AvailabilityService
              │
      ┌───────┴───────────────────────┐
      ▼                               ▼
Appointments DB               CalendarSyncManager
(Reference, Slots, Status)     (Google OAuth, iCal)
      │                               │
      ├─────────────────► Google Calendar API (Events, Meet, Free/Busy)
      ├─────────────────► celios/crm (Auto-create or link Lead)
      └─────────────────► celios/payment (Optional Prepayment/Deposit)
```

### Core Highlights
1. **Fully Abstract & Industry-Agnostic**: Supports medical clinics, consultations, hair salons/spas, coaching, equipment/room bookings, and interviews.
2. **Dual Audience**: Fully supports both **anonymous guests** (name, email, phone with secure signed cancellation/reschedule links) and **authenticated CMS users** (linked account history).
3. **Smart Availability & Buffer Engine**: Calculates open slots based on weekly schedules, date-specific overrides/holidays, service durations, buffer times before/after, minimum booking notice, and Google Calendar Free/Busy checks.
4. **Multi-User Google Calendar Synchronization**: Uses a single set of Google Cloud credentials in `.env` while allowing every admin and staff member to connect their individual Google Calendar with 1-click OAuth.
5. **Interactive FullCalendar Preview**: Integrated with `saade/filament-fullcalendar` (v5.0) providing Month, Week, Day, and List views, color-coded by service or staff, with quick-action modals.
6. **Visual Page Builder Block**: Includes `AppointmentBookingBlock` to embed scheduling on any CMS page.
7. **Multilingual**: Translated out-of-the-box in English (`en`), Serbian (`sr`), and Italian (`it`).

---

## 2. Google Calendar Integration Setup

### Step 1: Create a Google Cloud Project & Enable Calendar API
1. Navigate to the [Google Cloud Console](https://console.cloud.google.com/).
2. Create a new project (e.g. `Celios Appointments`).
3. In the left navigation, go to **APIs & Services** > **Library**.
4. Search for **Google Calendar API** and click **Enable**.

### Step 2: Configure OAuth Consent Screen
1. Go to **APIs & Services** > **OAuth consent screen**.
2. Select **External** (or **Internal** if within a Google Workspace organization).
3. Fill in your App name, user support email, and developer contact email.
4. Under **Scopes**, add:
   - `https://www.googleapis.com/auth/calendar.events` (Manage appointment events)
   - `https://www.googleapis.com/auth/calendar.readonly` (Read busy intervals)
5. Save and continue.

### Step 3: Create OAuth 2.0 Credentials
1. Go to **APIs & Services** > **Credentials** > **Create Credentials** > **OAuth client ID**.
2. Application type: **Web application**.
3. Name: `Celios CMS Appointments`.
4. Under **Authorized redirect URIs**, add:
   ```
   https://yourdomain.com/admin/appointments/oauth/google/callback
   ```
5. Click **Create** and copy your **Client ID** and **Client Secret**.

### Step 4: Environment Variables
Add the following to your `.env` file:

```env
# Appointments Calendar Driver
APPOINTMENT_CALENDAR_DRIVER=google

# Google OAuth Credentials (Central App Credentials)
GOOGLE_CALENDAR_CLIENT_ID="your-client-id.apps.googleusercontent.com"
GOOGLE_CALENDAR_CLIENT_SECRET="GOCSPX-your-client-secret"
GOOGLE_CALENDAR_REDIRECT_URI="${APP_URL}/admin/appointments/oauth/google/callback"
GOOGLE_CALENDAR_AUTO_MEET=true
```

### Step 5: Staff 1-Click Connection
- Staff members or admins go to **Appointments** > **My Schedule & Calendar** in the Filament admin panel.
- Click **"Connect Google Calendar"**.
- Grant consent with their Google account.
- Appointments booked with that staff member will now automatically sync to their personal Google Calendar, generate Google Meet links, and block conflicting personal events!

---

## 3. Public API Endpoints

| Method | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` | `/appointments/{slug}/slots?date=YYYY-MM-DD[&host_user_id=ID]` | Returns calculated open time slots for a given date. |
| `POST` | `/appointments/{slug}/book` | Submits a booking (guest or authenticated user). |
| `GET` | `/appointments/{referenceCode}/invite.ics?token={manage_token}` | Downloads standard iCalendar `.ics` file for calendar imports. |
| `POST` | `/appointments/{referenceCode}/cancel` | Cancels an appointment using the secure manage token. |

### Sample JSON: Booking Submission (`POST /appointments/consultation/book`)
```json
{
  "customer_name": "Jane Smith",
  "customer_email": "jane@example.com",
  "customer_phone": "+1-555-0199",
  "start_at": "2026-11-10T14:00:00Z",
  "host_user_id": 2,
  "customer_notes": "First time consultation regarding website redesign.",
  "intake_data": {
    "company_size": "10-50",
    "budget": "$5,000+"
  }
}
```

---

## 4. Programmatic Usage (Facade & Services)

```php
use Modules\Appointments\Facades\Appointments;
use Carbon\Carbon;

// 1. Create a booking programmatically
$appointment = Appointments::createBooking([
    'appointment_type_id' => 1,
    'host_user_id' => 2,
    'customer_name' => 'Alice Johnson',
    'customer_email' => 'alice@example.com',
    'start_at' => Carbon::parse('2026-11-12 10:00:00'),
]);

// 2. Reschedule
Appointments::rescheduleBooking($appointment, Carbon::parse('2026-11-13 14:00:00'), 'customer');

// 3. Cancel
Appointments::cancelBooking($appointment, 'Client requested cancellation', 'customer');
```

---

## 5. Filament Admin Panel Features

- **Calendar Preview (`/admin/appointments/calendar`)**: FullCalendar view with month, week, day, and list modes. Color-coded badges by service or status.
- **Appointments Management (`/admin/appointments`)**: Filterable table with tabs (`Upcoming`, `Pending Approval`, `Today`, `All`), CSV export, status updates, and Google Meet direct join links.
- **Appointment Types (`/admin/appointments/types`)**: Configure duration, buffer before/after, pricing, capacity, location (Google Meet, Zoom, In-person), and dynamic intake form fields.
- **My Schedule (`/admin/appointments/my-schedule`)**: Staff weekly working hours, date-specific holiday overrides, and Google Calendar connection management.
