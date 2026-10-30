@extends('cheft-rsvp::layouts.panel')

@section('title', __('cheft-rsvp::ui.reception'))

@section('rsvp-content')
    <x-ui.page
        :title="__('cheft-rsvp::ui.reception')"
        :description="__('cheft-rsvp::ui.reception_intro')"
        class="rsvp-reception"
    >
        <form
            method="POST"
            action="{{ route('rsvp.reception.lookup') }}"
            id="rsvp-lookup"
            class="rsvp-reception-form"
        >
            @csrf

            <x-ui.select
                id="event_id"
                name="event_id"
                :label="__('cheft-rsvp::ui.event')"
                required
            >
                <option value="">
                    {{ __('cheft-rsvp::ui.choose') }}
                </option>

                @foreach ($events as $event)
                    <option
                        value="{{ $event->id }}"
                        @selected(
                            is_scalar(old('event_id'))
                            && (string) old('event_id') === (string) $event->id
                        )
                    >
                        {{ $event->title }}
                    </option>
                @endforeach
            </x-ui.select>

            <div class="rsvp-camera">
                <video id="rsvp-video" playsinline muted hidden></video>
                <canvas id="rsvp-canvas" hidden></canvas>

                <p
                    id="rsvp-camera-status"
                    role="status"
                    data-ready="{{ __('cheft-rsvp::ui.camera_ready') }}"
                    data-error="{{ __('cheft-rsvp::ui.camera_error') }}"
                    data-found="{{ __('cheft-rsvp::ui.qr_found') }}"
                    data-loading="{{ __('cheft-rsvp::ui.camera_loading') }}"
                >
                    {{ __('cheft-rsvp::ui.camera_hint') }}
                </p>

                <div class="ui-form-actions">
                    <x-ui.button
                        type="button"
                        variant="secondary"
                        id="rsvp-camera-start"
                    >
                        {{ __('cheft-rsvp::ui.start_camera') }}
                    </x-ui.button>

                    <x-ui.button
                        type="button"
                        variant="secondary"
                        id="rsvp-camera-stop"
                        hidden
                    >
                        {{ __('cheft-rsvp::ui.stop_camera') }}
                    </x-ui.button>
                </div>
            </div>

            <x-ui.input
                id="identifier"
                name="identifier"
                :label="__('cheft-rsvp::ui.identifier')"
                maxlength="200"
                autocomplete="off"
                dir="ltr"
                required
            />

            <div class="ui-form-actions">
                <x-ui.button type="submit">
                    {{ __('cheft-rsvp::ui.send_otp') }}
                </x-ui.button>
            </div>

            @can('rsvp.override')
                <details class="rsvp-spaced">
                    <summary>
                        {{ __('cheft-rsvp::ui.supervisor_exception') }}
                    </summary>

                    <p>{{ __('cheft-rsvp::ui.bypass_hint') }}</p>

                    <x-ui.textarea
                        id="reason"
                        name="reason"
                        :label="__('cheft-rsvp::ui.reason')"
                        maxlength="1000"
                    />

                    <div class="ui-form-actions rsvp-exception-actions">
                        <x-ui.button
                            type="submit"
                            variant="secondary"
                            name="bypass"
                            value="1"
                        >
                            {{ __('cheft-rsvp::ui.bypass') }}
                        </x-ui.button>
                    </div>
                </details>
            @endcan
        </form>
    </x-ui.page>
@endsection

@push('scripts')
    <script
        src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/jsQR.js') }}"
        defer
    ></script>

    <script
        src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/reception.js') }}"
        defer
    ></script>
@endpush