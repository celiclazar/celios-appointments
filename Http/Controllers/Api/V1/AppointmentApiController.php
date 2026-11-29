<?php

namespace Modules\Appointments\Http\Controllers\Api\V1;

use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Appointments\Drivers\IcsDriver;
use Modules\Appointments\Http\Resources\V1\AppointmentResource;
use Modules\Appointments\Http\Resources\V1\AppointmentTypeResource;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentType;
use Modules\Appointments\Services\AvailabilityService;
use Modules\Appointments\Services\BookingService;
use Modules\Appointments\Services\CalendarSyncManager;

class AppointmentApiController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected AvailabilityService $availabilityService,
        protected BookingService $bookingService,
        protected CalendarSyncManager $calendarSyncManager,
        protected IcsDriver $icsDriver
    ) {}

    /**
     * List active appointment types and eligible hosts (Public / Headless).
     */
    public function types(): JsonResponse
    {
        $types = AppointmentType::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => AppointmentTypeResource::collection($types),
            'hosts' => $this->availabilityService->getEligibleHosts(),
        ]);
    }

    /**
     * Get available booking slots for an appointment type and date (Public / Headless).
     */
    public function slots(Request $request, string $slug): JsonResponse
    {
        $type = AppointmentType::where('slug', $slug)->where('is_active', true)->firstOrFail();
        $dateStr = $request->query('date', Carbon::today()->toDateString());

        try {
            $date = Carbon::parse((string) $dateStr);
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format provided.',
            ], 422);
        }

        $rawHostId = $request->query('host_user_id');
        $hostUserId = null;

        if ($rawHostId !== null && $rawHostId !== '') {
            if (! is_numeric($rawHostId) || (int) $rawHostId <= 0 || ! $this->availabilityService->isHostEligible((int) $rawHostId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selected staff member is not available.',
                ], 422);
            }

            $hostUserId = (int) $rawHostId;
        }

        $schedule = $this->availabilityService->resolveSchedule($hostUserId);
        $timezone = $this->availabilityService->resolveTimezone($schedule);

        $busyIntervals = [];
        if ($hostUserId) {
            $scheduleDay = Carbon::createFromFormat('Y-m-d', $date->format('Y-m-d'), $timezone);
            $busyIntervals = $this->calendarSyncManager->getBusyIntervals(
                $hostUserId,
                $scheduleDay->copy()->startOfDay(),
                $scheduleDay->copy()->endOfDay()
            );
        }

        $slots = $this->availabilityService->getSlotsForDate($type, $date, $hostUserId, $busyIntervals);

        return response()->json([
            'appointment_type' => new AppointmentTypeResource($type),
            'date' => $date->toDateString(),
            'timezone' => $timezone,
            'slots' => $slots->map(fn ($s) => $s->toArray())->values(),
        ]);
    }

    /**
     * Create a booking via headless API (supports optional or required Sanctum auth).
     */
    public function book(Request $request, string $slug): JsonResponse
    {
        $user = $request->user('sanctum');

        if (! $user && config('appointments.api.require_auth_for_booking', false)) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication is required to book an appointment.',
            ], 401);
        }

        $type = AppointmentType::where('slug', $slug)->where('is_active', true)->firstOrFail();

        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_email' => ['required', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'start_at' => ['required', 'date'],
            'host_user_id' => ['nullable', 'integer', 'min:1'],
            'customer_notes' => ['nullable', 'string', 'max:1000'],
            'intake_data' => ['nullable', 'array', 'max:50'],
        ]);

        if (! empty($validated['host_user_id']) && ! $this->availabilityService->isHostEligible((int) $validated['host_user_id'])) {
            throw ValidationException::withMessages([
                'host_user_id' => ['Selected staff member is not available for bookings.'],
            ]);
        }

        $validated['intake_data'] = $type->validateAndFilterIntakeData((array) ($validated['intake_data'] ?? []));
        $validated['appointment_type_id'] = $type->id;

        if ($user) {
            $validated['customer_user_id'] = $user->getKey();
        }

        try {
            $appointment = $this->bookingService->createBooking($validated)->load(['appointmentType', 'hostUser']);

            return response()->json([
                'success' => true,
                'message' => 'Appointment booked successfully.',
                'data' => new AppointmentResource($appointment),
                'manage_token' => $appointment->manage_token,
                'calendar_links' => $this->icsDriver->getAddToCalendarLinks($appointment),
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('API appointment booking failed', ['slug' => $slug, 'exception' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'Unable to complete booking at this time.'], 500);
        }
    }

    /**
     * List the authenticated Sanctum user's own appointments.
     */
    public function myAppointments(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $perPage = min(max($request->integer('per_page', 15), 1), 50);

        $appointments = Appointment::query()
            ->with(['appointmentType', 'hostUser'])
            ->where('customer_user_id', $user->getKey())
            ->orderByDesc('start_at')
            ->paginate($perPage)
            ->withQueryString();

        return AppointmentResource::collection($appointments);
    }

    /**
     * Cancel the authenticated Sanctum user's own appointment.
     */
    public function cancelOwn(Request $request, string $referenceCode): JsonResponse
    {
        $appointment = Appointment::where('reference_code', $referenceCode)->firstOrFail();

        if ((int) $appointment->customer_user_id !== (int) $request->user()->getKey()) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->bookingService->cancelBooking($appointment, $validated['cancellation_reason'] ?? null, 'customer');

            return response()->json([
                'success' => true,
                'message' => 'Appointment cancelled successfully.',
                'data' => new AppointmentResource($appointment->fresh(['appointmentType', 'hostUser'])),
            ]);
        } catch (\LogicException|\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Reschedule the authenticated Sanctum user's own appointment.
     */
    public function rescheduleOwn(Request $request, string $referenceCode): JsonResponse
    {
        $appointment = Appointment::where('reference_code', $referenceCode)->firstOrFail();

        if ((int) $appointment->customer_user_id !== (int) $request->user()->getKey()) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'start_at' => ['required', 'date'],
        ]);

        try {
            $updated = $this->bookingService->rescheduleBooking(
                $appointment,
                Carbon::parse($validated['start_at']),
                'customer'
            );

            return response()->json([
                'success' => true,
                'message' => 'Appointment rescheduled successfully.',
                'data' => new AppointmentResource($updated->load(['appointmentType', 'hostUser'])),
            ]);
        } catch (\LogicException|\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * List appointments with filtering and pagination (Admin / Sanctum).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Appointment::class);

        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(array_keys(Appointment::statuses()))],
            'appointment_type_id' => ['nullable', 'integer'],
            'host_user_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 15);
        $search = isset($validated['search']) ? trim($validated['search']) : null;

        $appointments = Appointment::query()
            ->with(['appointmentType', 'hostUser'])
            ->when(! empty($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->when(! empty($validated['appointment_type_id']), fn ($q) => $q->where('appointment_type_id', $validated['appointment_type_id']))
            ->when(! empty($validated['host_user_id']), fn ($q) => $q->where('host_user_id', $validated['host_user_id']))
            ->when(! empty($validated['from']), fn ($q) => $q->where('start_at', '>=', Carbon::parse($validated['from'])))
            ->when(! empty($validated['to']), fn ($q) => $q->where('end_at', '<=', Carbon::parse($validated['to'])))
            ->when($search !== null && $search !== '', function ($q) use ($search) {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
                $pattern = "%{$escaped}%";

                $q->where(function ($sub) use ($pattern) {
                    $sub->whereRaw("reference_code LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("customer_name LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("customer_email LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->orderByDesc('start_at')
            ->paginate($perPage)
            ->withQueryString();

        return AppointmentResource::collection($appointments);
    }

    /**
     * Create a new appointment (Admin / Sanctum).
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Appointment::class);

        $validated = $request->validate([
            'appointment_type_id' => ['required', 'integer', 'exists:appointment_types,id'],
            'host_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'customer_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_email' => ['required', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'start_at' => ['required', 'date'],
            'customer_notes' => ['nullable', 'string', 'max:2000'],
            'admin_notes' => ['nullable', 'string', 'max:2000'],
            'intake_data' => ['nullable', 'array', 'max:50'],
        ]);

        try {
            $appointment = $this->bookingService->createBooking($validated)->load(['appointmentType', 'hostUser']);

            return response()->json([
                'success' => true,
                'data' => new AppointmentResource($appointment),
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Show a single appointment (Admin / Sanctum).
     */
    public function show(Appointment $appointment): AppointmentResource
    {
        $this->authorize('view', $appointment);

        return new AppointmentResource($appointment->load(['appointmentType', 'hostUser']));
    }

    /**
     * Update appointment metadata / notes / status (Admin / Sanctum).
     */
    public function update(Request $request, Appointment $appointment): AppointmentResource
    {
        $this->authorize('update', $appointment);

        $validated = $request->validate([
            'host_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'customer_name' => ['sometimes', 'required', 'string', 'max:255'],
            'customer_email' => ['sometimes', 'required', 'email', 'max:255'],
            'customer_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'status' => ['sometimes', 'required', 'string', Rule::in(array_keys(Appointment::statuses()))],
            'meeting_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'customer_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'admin_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $appointment->update($validated);

        if ($appointment->isCancelled()) {
            $this->calendarSyncManager->removeAppointment($appointment);
        } elseif ($appointment->isConfirmed()) {
            $this->calendarSyncManager->syncAppointment($appointment);
        }

        return new AppointmentResource($appointment->fresh(['appointmentType', 'hostUser']));
    }

    /**
     * Confirm a pending appointment (Admin / Sanctum).
     */
    public function confirm(Appointment $appointment): JsonResponse
    {
        $this->authorize('update', $appointment);

        try {
            $confirmed = $this->bookingService->confirmBooking($appointment, 'admin');

            return response()->json([
                'success' => true,
                'data' => new AppointmentResource($confirmed->load(['appointmentType', 'hostUser'])),
            ]);
        } catch (\LogicException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Cancel an appointment bypassing customer cutoff (Admin / Sanctum).
     */
    public function cancel(Request $request, Appointment $appointment): JsonResponse
    {
        $this->authorize('update', $appointment);

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->bookingService->cancelBooking($appointment, $validated['cancellation_reason'] ?? null, 'admin');

            return response()->json([
                'success' => true,
                'data' => new AppointmentResource($appointment->fresh(['appointmentType', 'hostUser'])),
            ]);
        } catch (\LogicException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Reschedule an appointment (Admin / Sanctum).
     */
    public function reschedule(Request $request, Appointment $appointment): JsonResponse
    {
        $this->authorize('update', $appointment);

        $validated = $request->validate([
            'start_at' => ['required', 'date'],
        ]);

        try {
            $updated = $this->bookingService->rescheduleBooking(
                $appointment,
                Carbon::parse($validated['start_at']),
                'admin'
            );

            return response()->json([
                'success' => true,
                'data' => new AppointmentResource($updated->load(['appointmentType', 'hostUser'])),
            ]);
        } catch (\LogicException|\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Delete an appointment (Admin / Sanctum).
     */
    public function destroy(Appointment $appointment): JsonResponse
    {
        $this->authorize('delete', $appointment);

        $appointment->delete();

        return response()->json([
            'success' => true,
            'message' => 'Appointment deleted successfully.',
        ]);
    }

    /**
     * List all appointment types (Admin / Sanctum).
     */
    public function indexTypes(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', AppointmentType::class);

        $perPage = min(max($request->integer('per_page', 15), 1), 50);

        return AppointmentTypeResource::collection(
            AppointmentType::query()->orderBy('id')->paginate($perPage)->withQueryString()
        );
    }

    /**
     * Create an appointment type (Admin / Sanctum).
     */
    public function storeType(Request $request): JsonResponse
    {
        $this->authorize('create', AppointmentType::class);

        $validated = $request->validate([
            'title' => ['required', 'array'],
            'slug' => ['required', 'string', 'max:255', 'unique:appointment_types,slug'],
            'description' => ['nullable', 'array'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'slot_step_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'buffer_before_minutes' => ['nullable', 'integer', 'min:0', 'max:720'],
            'buffer_after_minutes' => ['nullable', 'integer', 'min:0', 'max:720'],
            'color' => ['nullable', 'string', 'max:20'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'location_type' => ['nullable', 'string', Rule::in(['in_person', 'phone', 'virtual_google_meet', 'virtual_zoom', 'custom'])],
            'location_details' => ['nullable', 'string', 'max:1000'],
            'min_booking_notice_hours' => ['nullable', 'integer', 'min:0'],
            'max_booking_ahead_days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'cancellation_cutoff_hours' => ['nullable', 'integer', 'min:0'],
            'custom_fields' => ['nullable', 'array'],
            'requires_confirmation' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $type = AppointmentType::create($validated);

        return response()->json([
            'success' => true,
            'data' => new AppointmentTypeResource($type),
        ], 201);
    }

    /**
     * Show an appointment type (Admin / Sanctum).
     */
    public function showType(AppointmentType $appointmentType): AppointmentTypeResource
    {
        $this->authorize('view', $appointmentType);

        return new AppointmentTypeResource($appointmentType);
    }

    /**
     * Update an appointment type (Admin / Sanctum).
     */
    public function updateType(Request $request, AppointmentType $appointmentType): AppointmentTypeResource
    {
        $this->authorize('update', $appointmentType);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'array'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('appointment_types', 'slug')->ignore($appointmentType->id)],
            'description' => ['sometimes', 'nullable', 'array'],
            'duration_minutes' => ['sometimes', 'required', 'integer', 'min:1', 'max:1440'],
            'slot_step_minutes' => ['sometimes', 'required', 'integer', 'min:1', 'max:1440'],
            'buffer_before_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:720'],
            'buffer_after_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:720'],
            'color' => ['sometimes', 'nullable', 'string', 'max:20'],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'location_type' => ['sometimes', 'nullable', 'string', Rule::in(['in_person', 'phone', 'virtual_google_meet', 'virtual_zoom', 'custom'])],
            'location_details' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'min_booking_notice_hours' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'max_booking_ahead_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:730'],
            'cancellation_cutoff_hours' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'custom_fields' => ['sometimes', 'nullable', 'array'],
            'requires_confirmation' => ['sometimes', 'nullable', 'boolean'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
        ]);

        $appointmentType->update($validated);

        return new AppointmentTypeResource($appointmentType->fresh());
    }

    /**
     * Delete an appointment type (Admin / Sanctum). Blocked when appointments still reference it.
     */
    public function destroyType(AppointmentType $appointmentType): JsonResponse
    {
        $this->authorize('delete', $appointmentType);

        if ($appointmentType->appointments()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete an appointment type that has existing appointments. Deactivate it instead.',
            ], 409);
        }

        $appointmentType->delete();

        return response()->json([
            'success' => true,
            'message' => 'Appointment type deleted successfully.',
        ]);
    }
}
