@extends('cheft-rsvp::layouts.guest')

@section('guest-page-class', 'rsvp-response-page rsvp-reception-page')

@section('title', __('cheft-rsvp::ui.reception'))

@section('rsvp-content')
    <section class="ui-page rsvp-response-card" aria-labelledby="rsvp-event-heading">
        <div class="ui-page-content">
        <form
            method="POST"
            action="{{ route('rsvp.reception.lookup', $event) }}"
            id="rsvp-lookup"
            class="rsvp-reception-form"
        >
            @csrf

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
                @if(app(\Hafezalkotob\CheftRsvp\Services\ReceptionPolicy::class)->staffCodeEnabled())
                <x-ui.button type="submit" name="staff_verification" value="1" variant="secondary">
                    {{ __('cheft-rsvp::ui.continue_with_staff_code') }}
                </x-ui.button>
                @endif
            </div>

        </form>
        </div>
    </section>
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