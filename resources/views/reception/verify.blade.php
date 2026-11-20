@extends('cheft-rsvp::layouts.guest')

@section('guest-page-class', 'rsvp-response-page rsvp-reception-page')

@section('title', __('cheft-rsvp::ui.verify'))

@section('rsvp-content')
    <x-ui.page
        :title="__('cheft-rsvp::ui.verify')"
        :description="$event->title.' · '.__('cheft-rsvp::ui.reception_otp_hint')"
        class="rsvp-response-card"
    >
        @if(app(\Hafezalkotob\CheftRsvp\Services\ReceptionPolicy::class)->staffCodeEnabled())
            <x-ui.alert type="warning">{{ __('cheft-rsvp::ui.reception_staff_code_hint') }}</x-ui.alert>
        @endif
        @if (in_array($smsStatus, ['failed', 'throttled', 'not_requested'], true))
            <x-ui.alert type="warning">{{ __('cheft-rsvp::ui.reception_sms_unavailable') }}</x-ui.alert>
        @endif
        @if ($withoutRsvp)
            <x-ui.alert type="warning">{{ __('cheft-rsvp::ui.reception_without_rsvp_hint') }}</x-ui.alert>
        @endif

        <form
            method="POST"
            action="{{ route('rsvp.reception.verify', $event) }}"
            class="rsvp-reception-form"
        >
            @csrf

            <input
                type="hidden"
                name="challenge"
                value="{{ $challenge }}"
            >

            <x-ui.input
                id="code"
                name="code"
                :label="__('cheft-rsvp::ui.otp')"
                :old-input="false"
                inputmode="numeric"
                maxlength="6"
                pattern="[0-9]{6}"
                autocomplete="off"
                dir="ltr"
                required
                autofocus
            />

            <div class="ui-form-actions">
                <x-ui.button type="submit">
                    {{ __('cheft-rsvp::ui.verify') }}
                </x-ui.button>

                <x-ui.button
                    :href="route('rsvp.reception.index', $event)"
                    variant="secondary"
                >
                    {{ __('cheft-rsvp::ui.back') }}
                </x-ui.button>
            </div>
        </form>
    </x-ui.page>
@endsection