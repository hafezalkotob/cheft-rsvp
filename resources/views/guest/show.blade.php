@extends('cheft-rsvp::layouts.guest')

@section('rsvp-content')
    <x-ui.page
        :title="$invitation->event->title"
        :description="$invitation->event->venue"
    >
        <p class="rsvp-eyebrow">
            {{ __('cheft-rsvp::ui.invitation') }}
        </p>

        <p class="rsvp-description">
            {{ $invitation->event->description }}
        </p>

        @if (! $verified)
            @guest
                <p>
                    {{ __('cheft-rsvp::ui.login_to_respond_hint') }}
                </p>

                <form
                    method="POST"
                    action="{{ route('rsvp.guest.login', $invitation->token) }}"
                >
                    @csrf

                    <div class="ui-form-actions">
                        <x-ui.button type="submit">
                            {{ __('cheft-rsvp::ui.login_to_respond') }}
                        </x-ui.button>
                    </div>
                </form>
            @else
                <x-ui.alert type="error">
                    {{ __('cheft-rsvp::ui.invitation_account_mismatch') }}
                </x-ui.alert>

                @can('profile.access')
                <x-ui.button
                    :href="route('panel.profile', ['tab' => 'rsvp'])"
                    variant="secondary"
                >
                    {{ __('cheft-rsvp::ui.back_to_account') }}
                </x-ui.button>
                @endcan
            @endguest
        @else

            <p>{{ $invitation->guest_name }}</p>

            <p class="rsvp-badge">
                {{ __('cheft-rsvp::ui.'.$invitation->response) }}
            </p>

            @if ($invitation->response === 'confirmed')
                <article class="rsvp-ticket" id="rsvp-ticket">
                    <div>
                        <span class="rsvp-eyebrow">
                            {{ __('cheft-rsvp::ui.pass') }}
                        </span>

                        <h2>{{ $invitation->event->title }}</h2>
                        <strong>{{ $invitation->guest_name }}</strong>

                        <p>{{ $invitation->slot?->label() }}</p>
                        <p>{{ $invitation->event->venue }}</p>

                        <p>
                            {{ __('cheft-rsvp::ui.companions') }}:
                            {{ $invitation->companions }}
                        </p>

                        <bdi class="rsvp-code" dir="ltr">
                            {{ $invitation->code }}
                        </bdi>
                    </div>

                    <img
                        src="{{ route('rsvp.guest.qr', $invitation->token) }}"
                        width="280"
                        height="280"
                        alt="{{ __('cheft-rsvp::ui.qr') }}"
                    >
                </article>

                <x-ui.button
                    type="button"
                    variant="secondary"
                    class="rsvp-no-print"
                    data-rsvp-print
                >
                    {{ __('cheft-rsvp::ui.print') }}
                </x-ui.button>

                <p>{{ __('cheft-rsvp::ui.card_hint') }}</p>
            @endif

            @if ($invitation->checkin)
                <x-ui.alert>
                    {{ __('cheft-rsvp::ui.already_checked_in') }}
                </x-ui.alert>
            @elseif ($invitation->event->status === 'published')
                @php
                    $deadline = $invitation->confirmed_at
                        ? ($invitation->event->change_deadline
                            ?? $invitation->event->response_deadline)
                        : $invitation->event->response_deadline;

                    $editable = (! $deadline || $deadline->isFuture())
                        && ! (
                            $invitation->response === 'confirmed'
                            && $invitation->slot
                            && now()->gte($invitation->slot->starts_at)
                        );

                    $selectedCompanions = old(
                        'companions',
                        $invitation->companions
                    );

                    $selectedSlot = old('slot_id', $invitation->slot_id);
                @endphp

                @if (! $editable)
                    <p role="status">
                        {{ __('cheft-rsvp::ui.deadline_passed') }}
                    </p>
                @else
                    <details
                        class="rsvp-reservation"
                        @if ($invitation->response !== 'confirmed' || $errors->any())
                            open
                        @endif
                    >
                        <summary>
                            {{ __('cheft-rsvp::ui.choose_or_edit') }}
                        </summary>

                        <form
                            method="POST"
                            action="{{ route('rsvp.guest.reserve', $invitation->token) }}"
                            data-rsvp-reservation
                        >
                            @csrf

                            <x-ui.select
                                id="companions"
                                name="companions"
                                :label="__('cheft-rsvp::ui.companions')"
                                data-rsvp-companions
                            >
                                @for ($n = 0; $n <= $invitation->event->max_companions; $n++)
                                    <option
                                        value="{{ $n }}"
                                        @selected(
                                            is_scalar($selectedCompanions)
                                            && (string) $selectedCompanions === (string) $n
                                        )
                                    >
                                        {{ $n }}
                                    </option>
                                @endfor
                            </x-ui.select>

                            <p>
                                {{ __('cheft-rsvp::ui.slot_hint') }}
                            </p>

                            <div class="rsvp-slots">
                                @forelse ($slots as $slot)
                                    @php
                                        $available = $slot->capacity - $slot->reserved;

                                        if (
                                            $invitation->response === 'confirmed'
                                            && $invitation->slot_id === $slot->id
                                        ) {
                                            $available += 1 + $invitation->companions;
                                        }
                                    @endphp

                                    <label
                                        class="rsvp-slot"
                                        data-rsvp-slot
                                        data-available="{{ $available }}"
                                    >
                                        <input
                                            type="radio"
                                            name="slot_id"
                                            value="{{ $slot->id }}"
                                            @checked(
                                                is_scalar($selectedSlot)
                                                && (string) $selectedSlot === (string) $slot->id
                                            )
                                            @disabled($available < 1)
                                            required
                                        >

                                        <span>
                                            <strong>{{ $slot->label() }}</strong>

                                            <small>
                                                {{ __('cheft-rsvp::ui.remaining') }}:
                                                {{ $available }}
                                            </small>

                                            <small
                                                data-full-label
                                                @if ($available > 0) hidden @endif
                                            >
                                                {{ __('cheft-rsvp::ui.capacity_full') }}
                                            </small>
                                        </span>
                                    </label>
                                @empty
                                    <p>{{ __('cheft-rsvp::ui.no_slots') }}</p>
                                @endforelse
                            </div>

                            @error('slot_id')
                                <p class="field-error" role="alert">
                                    {{ $message }}
                                </p>
                            @enderror

                            <div class="ui-form-actions rsvp-reservation-actions">
                                <x-ui.button
                                    type="submit"
                                    :disabled="$slots->isEmpty()"
                                >
                                    {{ __('cheft-rsvp::ui.confirm_reservation') }}
                                </x-ui.button>
                            </div>
                        </form>
                    </details>

                    <form
                        method="POST"
                        action="{{ route('rsvp.guest.cancel', $invitation->token) }}"
                        class="rsvp-spaced"
                        data-rsvp-confirm="{{ __('cheft-rsvp::ui.cancel_question') }}"
                    >
                        @csrf

                        @if ($invitation->response !== 'confirmed')
                            <input type="hidden" name="decline" value="1">
                        @endif

                        <x-ui.button type="submit" variant="secondary">
                            {{ __('cheft-rsvp::ui.'.(
                                $invitation->response === 'confirmed'
                                    ? 'cancel_reservation'
                                    : 'decline'
                            )) }}
                        </x-ui.button>
                    </form>
                @endif
            @else
                <p>{{ __('cheft-rsvp::ui.event_closed') }}</p>
            @endif
        @endif
    </x-ui.page>
@endsection