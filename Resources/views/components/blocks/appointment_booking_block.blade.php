@php
    $data = is_array($data ?? null) ? $data : [];
    $selectedTypeId = ! empty($data['appointment_type_id']) ? (int) $data['appointment_type_id'] : null;
    $preselectedHostId = ! empty($data['host_user_id']) ? (int) $data['host_user_id'] : null;
    $showTitle = $data['show_title'] ?? true;
    $showDescription = $data['show_description'] ?? true;
    $locale = app()->getLocale();

    $typesQuery = \Modules\Appointments\Models\AppointmentType::query()
        ->where('is_active', true)
        ->orderBy('id');

    if ($selectedTypeId) {
        $typesQuery->whereKey($selectedTypeId);
    }

    $types = $typesQuery->get();
    $hosts = app(\Modules\Appointments\Services\AvailabilityService::class)->getEligibleHosts()->values()->all();

    $typesPayload = $types->map(function (\Modules\Appointments\Models\AppointmentType $t) use ($locale) {
        return [
            'id' => $t->id,
            'slug' => $t->slug,
            'title' => $t->displayTitle($locale),
            'description' => (string) ($t->getTranslation('description', $locale, true) ?? ''),
            'duration_minutes' => (int) $t->duration_minutes,
            'formatted_price' => $t->formatted_price ?: __('appointments.free'),
            'color' => $t->color ?: '#4474bf',
            'location_type' => $t->location_type,
            'location_details' => $t->location_details,
            'max_booking_ahead_days' => max(1, (int) ($t->max_booking_ahead_days ?: 60)),
            'requires_confirmation' => (bool) $t->requires_confirmation,
            'custom_fields' => collect($t->custom_fields ?? [])->map(function ($field) {
                if (! is_array($field) || empty($field['key'])) {
                    return null;
                }

                return [
                    'key' => (string) $field['key'],
                    'label' => (string) ($field['label'] ?? $field['key']),
                    'type' => (string) ($field['type'] ?? 'text'),
                    'is_required' => (bool) ($field['is_required'] ?? false),
                    'options' => \Modules\Appointments\Models\AppointmentType::parseFieldOptions($field),
                ];
            })->filter()->values()->all(),
        ];
    })->values()->all();

    $authUser = auth()->user();
    $blockConfig = [
        'types' => $typesPayload,
        'hosts' => $hosts,
        'preselectedHostId' => $preselectedHostId ? (string) $preselectedHostId : '',
        'baseUrl' => url('/appointments'),
        'csrfToken' => csrf_token(),
        'today' => now()->toDateString(),
        'defaultCustomerName' => $authUser?->name ?? '',
        'defaultCustomerEmail' => $authUser?->email ?? '',
        'i18n' => [
            'genericError' => __('appointments.booking_generic_error'),
            'noSlots' => __('appointments.no_slots_available'),
            'cancelledSuccess' => __('appointments.appointment_cancelled_notice'),
        ],
    ];
    $blockUid = 'apt-booking-' . \Illuminate\Support\Str::random(8);
@endphp

@if (! empty($typesPayload))
    <section
        id="{{ $blockUid }}"
        class="{{ ! empty($inSection) ? 'w-full' : 'py-space-8 sm:py-space-12 max-w-max-content-width mx-auto px-gutter-md sm:px-gutter-lg w-full' }}"
    >
        <div
            x-data="celiosAppointmentBooking(@js($blockConfig))"
            x-init="init()"
            class="max-w-4xl mx-auto"
        >
            @if ($showTitle)
                <div class="text-center max-w-2xl mx-auto mb-8">
                    <h2
                        class="text-2xl sm:text-3xl lg:text-4xl font-display-lg font-bold text-on-surface tracking-tight break-words"
                        x-text="types.length === 1 && selectedType ? selectedType.title : '{{ e(__('appointments.booking_block_title')) }}'"
                    ></h2>
                    @if ($showDescription)
                        <p
                            x-show="types.length === 1 && selectedType && selectedType.description"
                            x-text="selectedType ? selectedType.description : ''"
                            class="mt-3 font-body-md text-body-md text-on-surface-variant leading-relaxed"
                        ></p>
                    @endif
                </div>
            @endif

            <div class="bg-surface-container-lowest rounded-2xl sm:rounded-3xl border border-surface-container-high/60 p-5 sm:p-8 md:p-10 shadow-sm space-y-8">
                {{-- Error Banner --}}
                <div
                    x-show="errorMessage"
                    x-cloak
                    class="p-4 rounded-xl bg-error-container/20 border border-error/30 text-error text-sm font-medium"
                    x-text="errorMessage"
                ></div>

                {{-- Confirmation Screen --}}
                <template x-if="bookingResult">
                    <div class="space-y-6 text-center py-4">
                        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-primary/10 text-primary">
                            <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                            </svg>
                        </div>

                        <div class="space-y-2">
                            <h3 class="text-xl sm:text-2xl font-bold text-on-surface">
                                <span x-show="!bookingCancelled && bookingResult.appointment.status === 'confirmed'">
                                    {{ __('appointments.booking_confirmed_heading') }}
                                </span>
                                <span x-show="!bookingCancelled && bookingResult.appointment.status === 'pending'">
                                    {{ __('appointments.booking_pending_heading') }}
                                </span>
                                <span x-show="bookingCancelled">
                                    {{ __('appointments.appointment_cancelled_notice') }}
                                </span>
                            </h3>
                            <p class="text-sm text-on-surface-variant">
                                {{ __('appointments.ref') }}:
                                <span class="font-mono font-semibold text-on-surface" x-text="bookingResult.appointment.reference_code"></span>
                            </p>
                            <p class="text-sm text-on-surface-variant" x-show="selectedSlot">
                                <span x-text="selectedDate"></span> &bull;
                                <span x-text="selectedSlot ? selectedSlot.formatted_time : ''"></span>
                                <span x-show="timezone" class="text-xs opacity-75" x-text="'(' + timezone + ')'"></span>
                            </p>
                        </div>

                        <div x-show="!bookingCancelled" class="flex flex-wrap items-center justify-center gap-3 pt-2">
                            <template x-if="bookingResult.appointment.meeting_url">
                                <a
                                    :href="bookingResult.appointment.meeting_url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-primary text-on-primary text-sm font-semibold hover:bg-primary-container transition"
                                >
                                    {{ __('appointments.join_meeting') }}
                                </a>
                            </template>

                            <a
                                :href="icsDownloadUrl()"
                                class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-surface-container-high bg-surface text-on-surface text-sm font-medium hover:bg-surface-container transition"
                            >
                                {{ __('appointments.download_ics') }}
                            </a>

                            <template x-if="bookingResult.calendar_links && bookingResult.calendar_links.google">
                                <a
                                    :href="bookingResult.calendar_links.google"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-surface-container-high bg-surface text-on-surface text-sm font-medium hover:bg-surface-container transition"
                                >
                                    Google Calendar
                                </a>
                            </template>

                            <template x-if="bookingResult.calendar_links && bookingResult.calendar_links.outlook">
                                <a
                                    :href="bookingResult.calendar_links.outlook"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-surface-container-high bg-surface text-on-surface text-sm font-medium hover:bg-surface-container transition"
                                >
                                    Outlook
                                </a>
                            </template>
                        </div>

                        <div class="pt-4 flex flex-wrap items-center justify-center gap-4 border-t border-surface-container-high/50">
                            <button
                                x-show="!bookingCancelled"
                                type="button"
                                @click="cancelCurrentBooking()"
                                :disabled="isCancelling"
                                class="text-xs font-semibold text-error hover:underline disabled:opacity-50 cursor-pointer"
                            >
                                {{ __('appointments.cancel_booking') }}
                            </button>

                            <button
                                type="button"
                                @click="resetBooking()"
                                class="text-xs font-semibold text-primary hover:underline cursor-pointer"
                            >
                                {{ __('appointments.book_another') }}
                            </button>
                        </div>
                    </div>
                </template>

                {{-- Booking Flow --}}
                <template x-if="!bookingResult">
                    <div class="space-y-8">
                        {{-- Step 1: Service Picker (when multiple active types) --}}
                        <div x-show="types.length > 1" class="space-y-3">
                            <label class="block text-sm font-semibold text-on-surface">
                                {{ __('appointments.select_appointment_type') }}
                            </label>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <template x-for="type in types" :key="type.id">
                                    <button
                                        type="button"
                                        @click="selectType(type)"
                                        class="text-left p-4 rounded-xl border transition cursor-pointer"
                                        :class="selectedType && selectedType.id === type.id
                                            ? 'border-primary bg-primary/5 ring-2 ring-primary/20'
                                            : 'border-surface-container-high bg-surface hover:border-primary/40'"
                                    >
                                        <div class="flex items-start justify-between gap-2">
                                            <span class="font-semibold text-sm text-on-surface" x-text="type.title"></span>
                                            <span class="shrink-0 text-xs font-semibold px-2 py-0.5 rounded-full bg-surface-container text-on-surface" x-text="type.formatted_price"></span>
                                        </div>
                                        <p x-show="type.description" x-text="type.description" class="mt-1 text-xs text-on-surface-variant line-clamp-2"></p>
                                        <div class="mt-2 text-xs text-on-surface-variant font-medium">
                                            <span x-text="type.duration_minutes + ' min'"></span>
                                        </div>
                                    </button>
                                </template>
                            </div>
                        </div>

                        {{-- Step 2: Host & Date Selection --}}
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div x-show="hosts.length > 0 && !preselectedHostId">
                                <label class="block text-xs font-semibold text-on-surface mb-1.5">
                                    {{ __('appointments.host_staff') }}
                                </label>
                                <select
                                    x-model="selectedHostId"
                                    @change="loadSlots()"
                                    class="block w-full rounded-xl border border-surface-container-high bg-surface text-on-surface px-4 py-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20 transition"
                                >
                                    <option value="">{{ __('appointments.unassigned') }}</option>
                                    <template x-for="host in hosts" :key="host.id">
                                        <option :value="String(host.id)" x-text="host.name"></option>
                                    </template>
                                </select>
                            </div>

                            <div :class="(hosts.length > 0 && !preselectedHostId) ? '' : 'sm:col-span-2'">
                                <label class="block text-xs font-semibold text-on-surface mb-1.5">
                                    {{ __('appointments.date') }} <span class="text-error">*</span>
                                </label>
                                <input
                                    type="date"
                                    x-model="selectedDate"
                                    :min="today"
                                    :max="maxDate()"
                                    @change="loadSlots()"
                                    class="block w-full rounded-xl border border-surface-container-high bg-surface text-on-surface px-4 py-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20 transition"
                                />
                            </div>
                        </div>

                        {{-- Step 3: Available Time Slots --}}
                        <div class="space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <label class="block text-sm font-semibold text-on-surface">
                                    {{ __('appointments.available_slots') }}
                                </label>
                                <span x-show="timezone" class="text-xs text-on-surface-variant" x-text="timezone"></span>
                            </div>

                            <div x-show="isLoadingSlots" class="text-sm text-on-surface-variant py-4">
                                {{ __('appointments.loading_slots') }}
                            </div>

                            <div x-show="!isLoadingSlots && slots.length === 0" class="p-4 rounded-xl bg-surface-container/40 text-sm text-on-surface-variant text-center">
                                {{ __('appointments.no_slots_available') }}
                            </div>

                            <div x-show="!isLoadingSlots && slots.length > 0" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-2.5">
                                <template x-for="slot in slots" :key="slot.start_at">
                                    <button
                                        type="button"
                                        @click="selectedSlot = slot"
                                        class="px-3 py-2.5 rounded-xl border text-xs sm:text-sm font-semibold transition cursor-pointer"
                                        :class="selectedSlot && selectedSlot.start_at === slot.start_at
                                            ? 'border-primary bg-primary text-on-primary shadow-sm'
                                            : 'border-surface-container-high bg-surface text-on-surface hover:border-primary/50'"
                                        x-text="slot.formatted_time"
                                    ></button>
                                </template>
                            </div>
                        </div>

                        {{-- Step 4: Customer & Custom Intake Form --}}
                        <form x-show="selectedSlot" x-cloak @submit.prevent="submitBooking()" class="space-y-5 pt-4 border-t border-surface-container-high/50">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-xs font-semibold text-on-surface mb-1.5">
                                        {{ __('appointments.customer_name') }} <span class="text-error">*</span>
                                    </label>
                                    <input
                                        type="text"
                                        x-model="form.customer_name"
                                        required
                                        maxlength="255"
                                        class="block w-full rounded-xl border border-surface-container-high bg-surface text-on-surface px-4 py-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20 transition"
                                    />
                                    <template x-if="fieldErrors.customer_name">
                                        <p class="mt-1 text-xs text-error" x-text="fieldErrors.customer_name[0]"></p>
                                    </template>
                                </div>

                                <div>
                                    <label class="block text-xs font-semibold text-on-surface mb-1.5">
                                        {{ __('appointments.customer_email') }} <span class="text-error">*</span>
                                    </label>
                                    <input
                                        type="email"
                                        x-model="form.customer_email"
                                        required
                                        maxlength="255"
                                        class="block w-full rounded-xl border border-surface-container-high bg-surface text-on-surface px-4 py-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20 transition"
                                    />
                                    <template x-if="fieldErrors.customer_email">
                                        <p class="mt-1 text-xs text-error" x-text="fieldErrors.customer_email[0]"></p>
                                    </template>
                                </div>

                                <div class="sm:col-span-2">
                                    <label class="block text-xs font-semibold text-on-surface mb-1.5">
                                        {{ __('appointments.customer_phone') }}
                                    </label>
                                    <input
                                        type="tel"
                                        x-model="form.customer_phone"
                                        maxlength="50"
                                        class="block w-full rounded-xl border border-surface-container-high bg-surface text-on-surface px-4 py-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20 transition"
                                    />
                                </div>
                            </div>

                            {{-- Dynamic Custom Intake Fields --}}
                            <template x-if="selectedType && selectedType.custom_fields && selectedType.custom_fields.length > 0">
                                <div class="space-y-4">
                                    <template x-for="field in selectedType.custom_fields" :key="field.key">
                                        <div>
                                            <label class="block text-xs font-semibold text-on-surface mb-1.5">
                                                <span x-text="field.label"></span>
                                                <span x-show="field.is_required" class="text-error">*</span>
                                            </label>

                                            <template x-if="field.type === 'textarea'">
                                                <textarea
                                                    rows="3"
                                                    x-model="form.intake_data[field.key]"
                                                    :required="field.is_required"
                                                    class="block w-full rounded-xl border border-surface-container-high bg-surface text-on-surface px-4 py-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20 transition"
                                                ></textarea>
                                            </template>

                                            <template x-if="field.type === 'select'">
                                                <select
                                                    x-model="form.intake_data[field.key]"
                                                    :required="field.is_required"
                                                    class="block w-full rounded-xl border border-surface-container-high bg-surface text-on-surface px-4 py-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20 transition"
                                                >
                                                    <option value="">--</option>
                                                    <template x-for="opt in field.options" :key="opt">
                                                        <option :value="opt" x-text="opt"></option>
                                                    </template>
                                                </select>
                                            </template>

                                            <template x-if="field.type === 'checkbox'">
                                                <label class="inline-flex items-center gap-2 text-sm text-on-surface cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        x-model="form.intake_data[field.key]"
                                                        :required="field.is_required"
                                                        class="h-4 w-4 rounded text-primary border-surface-container-high focus:ring-primary"
                                                    />
                                                    <span x-text="field.label"></span>
                                                </label>
                                            </template>

                                            <template x-if="field.type !== 'textarea' && field.type !== 'select' && field.type !== 'checkbox'">
                                                <input
                                                    type="text"
                                                    x-model="form.intake_data[field.key]"
                                                    :required="field.is_required"
                                                    class="block w-full rounded-xl border border-surface-container-high bg-surface text-on-surface px-4 py-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20 transition"
                                                />
                                            </template>

                                            <template x-if="fieldErrors['intake_data.' + field.key]">
                                                <p class="mt-1 text-xs text-error" x-text="fieldErrors['intake_data.' + field.key][0]"></p>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </template>

                            <div>
                                <label class="block text-xs font-semibold text-on-surface mb-1.5">
                                    {{ __('appointments.customer_notes') }}
                                </label>
                                <textarea
                                    rows="2"
                                    x-model="form.customer_notes"
                                    maxlength="1000"
                                    class="block w-full rounded-xl border border-surface-container-high bg-surface text-on-surface px-4 py-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20 transition"
                                ></textarea>
                            </div>

                            <div class="flex justify-end pt-2">
                                <button
                                    type="submit"
                                    :disabled="isSubmitting"
                                    class="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-8 py-3.5 rounded-xl bg-primary text-on-primary font-semibold text-sm hover:bg-primary-container shadow-md transition active:scale-[0.98] disabled:opacity-50 cursor-pointer"
                                >
                                    <span x-show="!isSubmitting">{{ __('appointments.confirm_booking') }}</span>
                                    <span x-show="isSubmitting">{{ __('appointments.booking_submitting') }}</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </template>
            </div>
        </div>
    </section>

    @once
        <script @nonce>
            window.celiosAppointmentBooking = function (config) {
                return {
                    types: config.types || [],
                    hosts: config.hosts || [],
                    preselectedHostId: config.preselectedHostId || '',
                    selectedType: null,
                    selectedHostId: config.preselectedHostId || '',
                    selectedDate: config.today,
                    today: config.today,
                    timezone: '',
                    slots: [],
                    selectedSlot: null,
                    isLoadingSlots: false,
                    isSubmitting: false,
                    isCancelling: false,
                    errorMessage: '',
                    fieldErrors: {},
                    bookingResult: null,
                    bookingCancelled: false,
                    form: {
                        customer_name: config.defaultCustomerName || '',
                        customer_email: config.defaultCustomerEmail || '',
                        customer_phone: '',
                        customer_notes: '',
                        intake_data: {},
                    },

                    init() {
                        if (this.types.length > 0) {
                            this.selectType(this.types[0]);
                        }
                    },

                    selectType(type) {
                        this.selectedType = type;
                        this.selectedSlot = null;
                        this.form.intake_data = {};
                        (type.custom_fields || []).forEach((f) => {
                            this.form.intake_data[f.key] = f.type === 'checkbox' ? false : '';
                        });
                        this.loadSlots();
                    },

                    maxDate() {
                        const days = this.selectedType ? (this.selectedType.max_booking_ahead_days || 60) : 60;
                        const d = new Date(this.today + 'T00:00:00Z');
                        d.setUTCDate(d.getUTCDate() + days);
                        return d.toISOString().slice(0, 10);
                    },

                    async loadSlots() {
                        if (!this.selectedType || !this.selectedDate) return;
                        this.isLoadingSlots = true;
                        this.errorMessage = '';
                        this.selectedSlot = null;
                        this.slots = [];

                        const params = new URLSearchParams({ date: this.selectedDate });
                        if (this.selectedHostId) {
                            params.set('host_user_id', this.selectedHostId);
                        }

                        try {
                            const res = await fetch(`${config.baseUrl}/${encodeURIComponent(this.selectedType.slug)}/slots?${params.toString()}`, {
                                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            });
                            const data = await res.json();
                            if (res.ok) {
                                this.slots = data.slots || [];
                                this.timezone = data.timezone || '';
                            } else {
                                this.errorMessage = data.message || config.i18n.genericError;
                            }
                        } catch (e) {
                            this.errorMessage = config.i18n.genericError;
                        } finally {
                            this.isLoadingSlots = false;
                        }
                    },

                    async submitBooking() {
                        if (!this.selectedType || !this.selectedSlot) return;
                        this.isSubmitting = true;
                        this.errorMessage = '';
                        this.fieldErrors = {};

                        const payload = {
                            customer_name: this.form.customer_name,
                            customer_email: this.form.customer_email,
                            customer_phone: this.form.customer_phone || null,
                            customer_notes: this.form.customer_notes || null,
                            start_at: this.selectedSlot.start_at,
                            host_user_id: this.selectedHostId ? Number(this.selectedHostId) : null,
                            intake_data: this.form.intake_data,
                        };

                        try {
                            const res = await fetch(`${config.baseUrl}/${encodeURIComponent(this.selectedType.slug)}/book`, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': config.csrfToken,
                                    'X-Requested-With': 'XMLHttpRequest',
                                },
                                body: JSON.stringify(payload),
                            });
                            const data = await res.json();
                            if (res.ok && data.success) {
                                this.bookingResult = data;
                                this.bookingCancelled = false;
                            } else if (res.status === 422) {
                                this.fieldErrors = data.errors || {};
                                this.errorMessage = data.message || config.i18n.genericError;
                            } else {
                                this.errorMessage = data.message || config.i18n.genericError;
                            }
                        } catch (e) {
                            this.errorMessage = config.i18n.genericError;
                        } finally {
                            this.isSubmitting = false;
                        }
                    },

                    icsDownloadUrl() {
                        if (!this.bookingResult) return '#';
                        const ref = encodeURIComponent(this.bookingResult.appointment.reference_code);
                        const tok = encodeURIComponent(this.bookingResult.appointment.manage_token || '');
                        return `${config.baseUrl}/${ref}/invite.ics?token=${tok}`;
                    },

                    async cancelCurrentBooking() {
                        if (!this.bookingResult) return;
                        this.isCancelling = true;
                        this.errorMessage = '';

                        try {
                            const ref = encodeURIComponent(this.bookingResult.appointment.reference_code);
                            const res = await fetch(`${config.baseUrl}/${ref}/cancel`, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': config.csrfToken,
                                    'X-Requested-With': 'XMLHttpRequest',
                                },
                                body: JSON.stringify({
                                    manage_token: this.bookingResult.appointment.manage_token,
                                }),
                            });
                            const data = await res.json();
                            if (res.ok && data.success) {
                                this.bookingCancelled = true;
                            } else {
                                this.errorMessage = data.message || config.i18n.genericError;
                            }
                        } catch (e) {
                            this.errorMessage = config.i18n.genericError;
                        } finally {
                            this.isCancelling = false;
                        }
                    },

                    resetBooking() {
                        this.bookingResult = null;
                        this.bookingCancelled = false;
                        this.selectedSlot = null;
                        this.errorMessage = '';
                        this.fieldErrors = {};
                        this.loadSlots();
                    },
                };
            };
        </script>
    @endonce
@endif
