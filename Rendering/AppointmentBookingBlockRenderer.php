<?php

namespace Modules\Appointments\Rendering;

use Celios\Core\Rendering\Blocks\AbstractBlockRenderer;
use Celios\Core\Rendering\RenderContext;
use Celios\Core\Rendering\Support\BlockData;
use Illuminate\Support\Str;
use Modules\Appointments\Models\AppointmentType;
use Modules\Appointments\Services\AvailabilityService;

class AppointmentBookingBlockRenderer extends AbstractBlockRenderer
{
    public function __construct(
        private readonly AvailabilityService $availabilityService,
    ) {}

    public function type(): string
    {
        return 'appointment_booking_block';
    }

    /**
     * @return array<string, mixed>
     */
    public function prepare(BlockData $data, RenderContext $context): array
    {
        $selectedTypeId = $data->int('appointment_type_id') ?: null;
        $preselectedHostId = $data->int('host_user_id') ?: null;
        $locale = $context->locale;

        $typesQuery = AppointmentType::query()
            ->where('is_active', true)
            ->orderBy('id');

        if ($selectedTypeId) {
            $typesQuery->whereKey($selectedTypeId);
        }

        $types = $typesQuery->get();
        $hosts = $this->availabilityService->getEligibleHosts()->values()->all();

        $typesPayload = $types->map(function (AppointmentType $t) use ($locale): array {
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
                        'options' => AppointmentType::parseFieldOptions($field),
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
            'defaultCustomerName' => $authUser ? (string) ($authUser->name ?? '') : '',
            'defaultCustomerEmail' => $authUser ? (string) ($authUser->email ?? '') : '',
            'i18n' => [
                'genericError' => __('appointments.booking_generic_error'),
                'noSlots' => __('appointments.no_slots_available'),
                'cancelledSuccess' => __('appointments.appointment_cancelled_notice'),
            ],
        ];

        return [
            'showTitle' => $data->bool('show_title', true),
            'showDescription' => $data->bool('show_description', true),
            'inSection' => $context->inSection,
            'typesPayload' => $typesPayload,
            'blockConfig' => $blockConfig,
            'blockUid' => 'apt-booking-'.Str::random(8),
        ];
    }

    /**
     * @param  array<string, mixed>  $viewData
     */
    public function shouldRender(array $viewData): bool
    {
        return ! empty($viewData['typesPayload']);
    }

    /**
     * Contains csrfToken, today's date, and authenticated customer defaults — never cache.
     */
    public function isCacheable(BlockData $data, RenderContext $context): bool
    {
        return false;
    }

    /**
     * @return array<int, string>
     */
    public function cacheDependencies(): array
    {
        return ['appointments'];
    }
}
