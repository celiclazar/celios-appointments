<x-filament-panels::page>
    @php
        $connection = $this->getGoogleConnection();
        $needsReauth = $connection?->needsReauthorization() ?? false;
        $isConfigured = app(\Modules\Appointments\Drivers\GoogleCalendarDriver::class)->isConfigured();
    @endphp

    {{-- Google Calendar OAuth Connection Box --}}
    <div class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
        <div class="flex flex-col lg:flex-row items-start lg:items-center justify-between gap-6">
            <div class="flex items-start gap-4">
                <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-blue-600 dark:bg-blue-950/50 dark:text-blue-400">
                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M19.5 4H18V2.5a.75.75 0 0 0-1.5 0V4h-9V2.5a.75.75 0 0 0-1.5 0V4H4.5A2.5 2.5 0 0 0 2 6.5v13A2.5 2.5 0 0 0 4.5 22h15a2.5 2.5 0 0 0 2.5-2.5v-13A2.5 2.5 0 0 0 19.5 4Zm1 15.5a1 1 0 0 1-1 1h-15a1 1 0 0 1-1-1V9h17v10.5ZM20.5 7.5h-17v-1a1 1 0 0 1 1-1h15a1 1 0 0 1 1 1v1Z"/>
                    </svg>
                </div>
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-3">
                        <h3 class="text-base font-semibold text-gray-950 dark:text-white">
                            {{ __('appointments.google_calendar_sync') }}
                        </h3>
                        @if ($connection && ! $needsReauth)
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-800/40">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                                {{ __('appointments.google_connected') }}
                            </span>
                        @elseif ($connection && $needsReauth)
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-950/50 dark:text-amber-300 border border-amber-200 dark:border-amber-800/50">
                                <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                                {{ __('appointments.google_reconnect_required') }}
                            </span>
                        @endif
                    </div>
                    <p class="text-sm text-gray-500 dark:text-gray-400 max-w-2xl">
                        {{ __('appointments.google_desc') }}
                    </p>
                    @if ($connection && !empty($connection->calendar_id))
                        <p class="text-xs text-gray-400 dark:text-gray-500 font-mono pt-1">
                            Calendar: {{ $connection->calendar_id }}
                        </p>
                    @endif
                    @if ($connection && ! $needsReauth)
                        <div class="pt-2 flex flex-wrap items-center gap-2">
                            <label for="google_sync_mode" class="text-xs font-medium text-gray-600 dark:text-gray-400">
                                {{ __('appointments.sync_mode') }}:
                            </label>
                            <select
                                id="google_sync_mode"
                                wire:model="googleSyncMode"
                                wire:change="updateGoogleSyncMode"
                                class="rounded-lg border-gray-300 bg-white px-2.5 py-1 text-xs text-gray-800 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200"
                            >
                                @foreach (\Modules\Appointments\Models\AppointmentCalendarConnection::syncModes() as $modeKey => $modeLabel)
                                    <option value="{{ $modeKey }}">{{ $modeLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    @if ($connection && $needsReauth)
                        <div class="mt-2 flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800 dark:bg-amber-950/40 dark:text-amber-300 border border-amber-200 dark:border-amber-800/50">
                            <svg class="h-4 w-4 shrink-0 mt-0.5 text-amber-600 dark:text-amber-400" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495ZM10 5a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 5Zm0 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd"/>
                            </svg>
                            <span>{{ __('appointments.google_token_expired_notice') }}</span>
                        </div>
                    @endif
                    @if (! $connection && ! $isConfigured)
                        <div class="mt-2 flex items-center gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800 dark:bg-amber-950/40 dark:text-amber-300 border border-amber-200 dark:border-amber-800/50">
                            <svg class="h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495ZM10 5a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 5Zm0 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd"/>
                            </svg>
                            <span>{{ __('appointments.google_not_configured_notice') }}</span>
                        </div>
                    @endif
                </div>
            </div>

            <div class="shrink-0 w-full sm:w-auto flex flex-wrap items-center justify-end gap-2">
                @if ($connection && $needsReauth)
                    <a
                        href="{{ route('appointments.google.redirect') }}"
                        class="inline-flex items-center justify-center gap-2 rounded-lg bg-amber-600 px-3.5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-600 focus:ring-offset-2 transition active:scale-[0.98]"
                    >
                        {{ __('appointments.google_reconnect') }}
                    </a>
                @endif

                @if ($connection)
                    <form method="POST" action="{{ route('appointments.google.disconnect') }}" class="inline">
                        @csrf
                        <x-filament::button
                            type="submit"
                            color="danger"
                            outlined
                            size="sm"
                            icon="heroicon-o-link-slash"
                        >
                            {{ __('appointments.google_disconnect') }}
                        </x-filament::button>
                    </form>
                @else
                    <a
                        href="{{ route('appointments.google.redirect') }}"
                        class="inline-flex items-center justify-center gap-2.5 rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-600 focus:ring-offset-2 transition active:scale-[0.98]"
                    >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M12.24 10.285V14.4h6.806c-.275 1.765-2.056 5.174-6.806 5.174-4.095 0-7.439-3.389-7.439-7.574s3.345-7.574 7.439-7.574c2.33 0 3.891.989 4.785 1.849l3.254-3.138C18.189 1.186 15.479 0 12.24 0c-6.635 0-12 5.365-12 12s5.365 12 12 12c6.926 0 11.52-4.869 11.52-11.726 0-.788-.085-1.39-.189-1.989H12.24z"/>
                        </svg>
                        {{ __('appointments.google_connect') }}
                    </a>
                @endif
            </div>
        </div>
    </div>

    {{-- Working Hours & Overrides Form --}}
    <form wire:submit.prevent="save" class="space-y-6">
        {{ $this->form }}

        <div class="flex items-center justify-end gap-3 pt-2">
            <x-filament::button type="submit" size="lg" icon="heroicon-o-check">
                {{ __('appointments.save_schedule') }}
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
