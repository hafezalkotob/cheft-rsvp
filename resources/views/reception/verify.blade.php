@extends('cheft-rsvp::layouts.panel')

@section('title', __('cheft-rsvp::ui.verify'))

@section('rsvp-content')
    <x-ui.page
        :title="__('cheft-rsvp::ui.verify')"
        :description="__('cheft-rsvp::ui.reception_otp_hint')"
        class="rsvp-reception"
    >
        <form
            method="POST"
            action="{{ route('rsvp.reception.verify') }}"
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
                    :href="route('rsvp.reception.index')"
                    variant="secondary"
                >
                    {{ __('cheft-rsvp::ui.back') }}
                </x-ui.button>
            </div>
        </form>
    </x-ui.page>
@endsection