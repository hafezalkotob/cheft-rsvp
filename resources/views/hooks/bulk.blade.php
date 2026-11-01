@can('rsvp.invite')
    @can('users.view')
        @php
            $rsvpEvents = $events
                ?? \Hafezalkotob\CheftRsvp\Models\Event::query()
                    ->where('status', 'published')
                    ->latest()
                    ->get();

            $selectedEvent = old('event_id', request('event_id'));
        @endphp

        <form
            id="rsvp-bulk"
            method="POST"
            action="{{ route('rsvp.admin.invite') }}"
            class="rsvp-bulk"
        >
            @csrf

            <x-ui.select
                id="rsvp-event"
                name="event_id"
                :label="__('cheft-rsvp::ui.event')"
                required
            >
                <option value="">
                    {{ __('cheft-rsvp::ui.choose') }}
                </option>

                @foreach ($rsvpEvents as $rsvpEvent)
                    <option
                        value="{{ $rsvpEvent->id }}"
                        @selected(
                            is_scalar($selectedEvent)
                            && (string) $selectedEvent === (string) $rsvpEvent->id
                        )
                    >
                        {{ $rsvpEvent->title }}
                    </option>
                @endforeach
            </x-ui.select>

            <x-ui.button
                type="submit"
                :disabled="$rsvpEvents->isEmpty()"
            >
                {{ __('cheft-rsvp::ui.send_selected') }}
            </x-ui.button>

            <p class="field-hint rsvp-selection-hint">
                {{ __('cheft-rsvp::ui.selection_hint') }}
            </p>

            @error('guest_ids')
                <p class="field-error" role="alert">{{ $message }}</p>
            @enderror
        </form>
    @endcan
@endcan

@once('cheft-rsvp-styles')
    @push('styles')
        <link
            rel="stylesheet"
            href="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/rsvp.css') }}"
        >
    @endpush
@endonce

@once('cheft-rsvp-bulk-script')
    @push('scripts')
        <script
            src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/bulk.js') }}"
            defer
        ></script>
    @endpush
@endonce