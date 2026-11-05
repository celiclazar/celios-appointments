<?php

namespace Modules\Appointments\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Appointments\Drivers\IcsDriver;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentType;
use Modules\Appointments\Services\AvailabilityService;
use Modules\Appointments\Services\BookingService;
use Modules\Appointments\Services\CalendarSyncManager;

class PublicBookingController extends Controller
{
    public function __construct(
        protected AvailabilityService $availabilityService,
        protected BookingService $bookingService,
        protected CalendarSyncManager $calendarSyncManager,
        protected IcsDriver $icsDriver
    ) {}

    /**
     * Get available slots for a specific date and appointment type.
     */
    public function getSlots(Request $request, string $slug): JsonResponse
    {
        $type = AppointmentType::where('slug', $slug)->where('is_active', true)->firstOrFail();
        $dateStr = $request->query('date', Carbon::today()->toDateString());
        $date = Carbon::parse($dateStr);
        $hostUserId = $request->query('host_user_id') ? (int) $request->query('host_user_id') : null;

        $busyIntervals = [];
        if ($hostUserId) {
            $busyIntervals = $this->calendarSyncManager->getBusyIntervals($hostUserId, $date->copy()->startOfDay(), $date->copy()->endOfDay());
        }

        $slots = $this->availabilityService->getSlotsForDate($type, $date, $hostUserId, $busyIntervals);

        return response()->json([
            'appointment_type' => [
                'id' => $type->id,
                'title' => $type->displayTitle(),
                'duration_minutes' => $type->duration_minutes,
                'price' => $type->price,
                'currency' => $type->currency,
            ],
            'date' => $date->toDateString(),
            'slots' => $slots->map(fn ($s) => $s->toArray())->values(),
        ]);
    }

    /**
     * Submit an appointment booking.
     */
    public function store(Request $request, string $slug): JsonResponse
    {
        $type = AppointmentType::where('slug', $slug)->where('is_active', true)->firstOrFail();

        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'customer_email' => 'required|email|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'start_at' => 'required|date',
            'host_user_id' => 'nullable|exists:users,id',
            'customer_notes' => 'nullable|string|max:1000',
            'intake_data' => 'nullable|array',
        ]);

        $validated['appointment_type_id'] = $type->id;

        // Auto-link registered user if logged in
        if (auth()->check()) {
            $validated['customer_user_id'] = auth()->id();
        }

        try {
            $appointment = $this->bookingService->createBooking($validated);
            $calendarLinks = $this->icsDriver->getAddToCalendarLinks($appointment);

            return response()->json([
                'success' => true,
                'message' => 'Appointment booked successfully.',
                'appointment' => [
                    'reference_code' => $appointment->reference_code,
                    'status' => $appointment->status,
                    'start_at' => $appointment->start_at->toIso8601String(),
                    'end_at' => $appointment->end_at->toIso8601String(),
                    'meeting_url' => $appointment->meeting_url,
                    'manage_token' => $appointment->manage_token,
                ],
                'calendar_links' => $calendarLinks,
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Booking failed: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Download .ics iCalendar file.
     */
    public function downloadIcs(string $referenceCode, Request $request): Response
    {
        $appointment = Appointment::where('reference_code', $referenceCode)->firstOrFail();
        $token = $request->query('token');

        if ($appointment->manage_token !== $token && ! auth()->check()) {
            abort(403, 'Invalid calendar invite token.');
        }

        $icsContent = $this->icsDriver->generateForAppointment($appointment);

        return response($icsContent, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="appointment-' . $appointment->reference_code . '.ics"',
        ]);
    }

    /**
     * Cancel an appointment via token.
     */
    public function cancel(Request $request, string $referenceCode): JsonResponse
    {
        $appointment = Appointment::where('reference_code', $referenceCode)->firstOrFail();
        $token = $request->input('manage_token');

        if ($appointment->manage_token !== $token && (! auth()->check() || auth()->id() !== $appointment->customer_user_id)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized cancellation request.'], 403);
        }

        $reason = $request->input('cancellation_reason');

        try {
            $this->bookingService->cancelBooking($appointment, $reason, 'customer');

            return response()->json([
                'success' => true,
                'message' => 'Appointment has been cancelled.',
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
