@extends('cheft-rsvp::layouts.panel')

@section('title', $invitation->guest_name)

@section('rsvp-content')
    <x-ui.page
        :title="$invitation->guest_name"
        class="rsvp-reception"
    >
        <p>
            <bdi dir="ltr">{{ \App\Support\MobileNumber::display($invitation->mobile) }}</bdi>
            ·
            <bdi dir="ltr">{{ $invitation->code }}</bdi>
        </p>

        <h2>{{ $invitation->event->title }}</h2>

        <dl class="rsvp-facts">
            <dt>{{ __('cheft-rsvp::ui.response') }}</dt>
            <dd>{{ __('cheft-rsvp::ui.'.$invitation->response) }}</dd>

            <dt>{{ __('cheft-rsvp::ui.slot') }}</dt>
            <dd>{{ $invitation->slot?->label() ?? '—' }}</dd>

            <dt>{{ __('cheft-rsvp::ui.companions') }}</dt>
            <dd>{{ $invitation->companions }}</dd>

            <dt>{{ __('cheft-rsvp::ui.current_time') }}</dt>
            <dd>
                <bdi dir="ltr">
                    {{ app(\App\Support\DatePresenter::class)->dateTime(now()) }}
                </bdi>
            </dd>
        </dl>

        @if ($invitation->checkin)
            <x-ui.alert>
                {{ __('cheft-rsvp::ui.already_checked_in') }}
                ·
                <bdi dir="ltr">
                    {{ app(\App\Support\DatePresenter::class)->dateTime(
                        $invitation->checkin->arrived_at
                    ) }}
                </bdi>
            </x-ui.alert>
        @else
            @php
                $timing = 'unreserved';

                if ($invitation->response === 'confirmed' && $invitation->slot) {
                    $currentTime = now();

                    $earliestArrival = $invitation->slot->starts_at
                        ->copy()
                        ->subMinutes($invitation->event->early_minutes);

                    $latestArrival = $invitation->slot->ends_at
                        ->copy()
                        ->addMinutes($invitation->event->late_minutes);

                    $timing = $currentTime->lt($earliestArrival)
                        ? 'early'
                        : ($currentTime->gt($latestArrival) ? 'late' : 'on_time');
                }
            @endphp

            <p class="rsvp-badge">
                {{ __('cheft-rsvp::ui.'.$timing) }}
            </p>

            <form
                method="POST"
                action="{{ route('rsvp.reception.checkin', $invitation) }}"
                class="rsvp-reception-form"
            >
                @csrf

                <x-ui.input
                    id="companions"
                    name="companions"
                    type="number"
                    :label="__('cheft-rsvp::ui.actual_companions')"
                    :value="$invitation->companions"
                    min="0"
                    :max="$invitation->event->max_companions"
                    required
                />

                @can('rsvp.override')
                    <x-ui.checkbox
                        id="exception"
                        name="exception"
                        :label="__('cheft-rsvp::ui.exception')"
                        :checked="(string) old('exception', '0') === '1'"
                    />

                    <x-ui.textarea
                        id="reason"
                        name="reason"
                        :label="__('cheft-rsvp::ui.reason')"
                        maxlength="1000"
                    />
                @endcan

                <p class="field-hint">
                    {{ __('cheft-rsvp::ui.checkin_hint') }}
                </p>

                <div class="ui-form-actions">
                    <x-ui.button type="submit">
                        {{ __('cheft-rsvp::ui.check_in') }}
                    </x-ui.button>
                </div>
            </form>
        @endif

        <div class="ui-form-actions rsvp-next-guest">
            <x-ui.button
                :href="route('rsvp.reception.index')"
                variant="secondary"
            >
                {{ __('cheft-rsvp::ui.next_guest') }}
            </x-ui.button>
        </div>
    </x-ui.page>
@endsection