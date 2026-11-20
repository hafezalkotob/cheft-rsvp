@extends('cheft-rsvp::layouts.guest')
@section('title', $invitation->event->title)
@section('guest-page-class', 'rsvp-response-page')
@section('rsvp-content')
<section class="ui-page rsvp-response-card" aria-label="{{ ($cardOnly || ($verified && $answered && !$editing)) ? ($invitation->response === 'confirmed' ? __('cheft-rsvp::ui.attendance_card_title', ['event' => $invitation->event->title]) : __('cheft-rsvp::ui.response_summary')) : __('cheft-rsvp::ui.invitation_response') }}">
<div class="ui-page-content">
@if($invitation->event->status === 'cancelled')
    <x-ui.alert type="error">{{ __('cheft-rsvp::ui.event_cancelled_guest') }}</x-ui.alert>
@elseif(!$verified && !$cardOnly)
    <p class="rsvp-description">{{ $invitation->event->description }}</p>
    @guest
        <p>{{ __('cheft-rsvp::ui.login_to_respond_hint') }}</p>
        <form method="POST" action="{{ route('rsvp.guest.login', $invitation->token) }}">
            @csrf
            <div class="ui-form-actions">
                <x-ui.button type="submit">{{ __('cheft-rsvp::ui.login_to_respond') }}</x-ui.button>
            </div>
        </form>
    @else
        <x-ui.alert type="error">{{ __('cheft-rsvp::ui.invitation_account_mismatch') }}</x-ui.alert>
    @endguest
@elseif(!$levelAllowed && !$cardOnly)
    <x-ui.alert>{{ __('cheft-rsvp::ui.event_level_mismatch') }}</x-ui.alert>
    <p>{{ __('cheft-rsvp::ui.allowed_levels') }}: @foreach($invitation->event->clubLevels as $level)<x-ui.club-level :level="$level" /> @endforeach</p>
    @if($upgradeParameters)
        <div class="ui-form-actions"><x-ui.button :href="route('panel.club.checkout', $upgradeParameters + ['return_to' => route('rsvp.guest.show', $invitation->token, false)])">{{ __('cheft-rsvp::ui.upgrade_continue') }}</x-ui.button></div>
    @endif
@else
    @if($answered && !$editing)
        <div data-rsvp-summary>
            @if($invitation->response === 'confirmed')
                @include('cheft-rsvp::guest.ticket')
                @if($verified && $invitation->guests->isNotEmpty())
                    <section class="rsvp-companion-summary" aria-labelledby="rsvp-companion-title">
                        <h3 id="rsvp-companion-title">{{ __('cheft-rsvp::ui.companion_list') }}</h3>
                        <ol>
                            @foreach($invitation->guests as $guest)
                                <li><span>{{ $guest->first_name }} {{ $guest->last_name }}</span> — <bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($guest->phone) }}</bdi></li>
                            @endforeach
                        </ol>
                    </section>
                @endif
            @else
                <p>{{ __('cheft-rsvp::ui.decline_thanks') }}</p>
            @endif
            @if($invitation->response === 'confirmed' || $editable)
                <div class="ui-form-actions rsvp-card-actions rsvp-ticket-actions">
                    @if($invitation->response === 'confirmed')<x-ui.button type="button" class="rsvp-no-print" data-rsvp-print>{{ __('cheft-rsvp::ui.print') }}</x-ui.button>@endif
                    @if($editable)<x-ui.button variant="secondary" :href="route('rsvp.guest.show', [$invitation->token, 'edit' => 1, 'step' => 1])">{{ __('cheft-rsvp::ui.edit_response') }}</x-ui.button>@endif
                </div>
            @endif
        </div>
    @elseif($editable)
        @php
            $stepUrl = fn ($number) => route('rsvp.guest.show', array_filter([$invitation->token, 'step' => $number, 'edit' => $editing ? 1 : null], fn ($value) => $value !== null));
        @endphp
        <ol class="rsvp-steps" aria-label="{{ __('cheft-rsvp::ui.response_steps') }}">
            @foreach(['invitation_step', 'companions_step', 'slot_step'] as $key)
                <li class="{{ $step > $loop->iteration ? 'is-complete' : '' }}" @if($step === $loop->iteration) aria-current="step" @endif><span class="rsvp-step-number" aria-hidden="true">{{ $loop->iteration }}</span><span class="rsvp-step-title">{{ __('cheft-rsvp::ui.'.$key) }}</span></li>
            @endforeach
        </ol>
        <section data-rsvp-step="{{ $step }}">
        @if($step === 1)
            <p class="rsvp-invitation-greeting"><strong>{{ $invitation->guest->salutationName() }}</strong></p>
            <p class="rsvp-description">{{ filled($invitation->event->description) ? $invitation->event->description : __('cheft-rsvp::ui.default_invitation_text') }}</p>
            <p class="rsvp-continue-hint">{{ __('cheft-rsvp::ui.continue_hint') }}</p>
            <div class="ui-form-actions rsvp-card-actions rsvp-response-actions">
                <x-ui.button :href="$stepUrl(2)">{{ __('cheft-rsvp::ui.continue') }}</x-ui.button>
                @include('cheft-rsvp::guest.decline-form')
            </div>
        @elseif($step === 2)
            <form method="POST" action="{{ route('rsvp.guest.companions', $invitation->token) }}" class="ui-form-stack" data-rsvp-companion-form data-maximum="{{ $invitation->event->max_companions }}">
                @csrf
                <input type="hidden" name="_guest_form" value="{{ $invitation->token }}">
                <x-ui.switch :inline="true" name="has_companions" :label="__('cheft-rsvp::ui.has_companions').' ('.__('cheft-rsvp::ui.companion_maximum_short', ['count' => $invitation->event->max_companions]).')'" :checked="$hasCompanions" :disabled="$invitation->event->max_companions === 0" data-guest-switch />
                <div data-guest-rows @if(!$hasCompanions) hidden @endif>
                    @foreach($guestRows ?: [['first_name'=>'','last_name'=>'','phone'=>'']] as $index=>$row)
                        @include('cheft-rsvp::guest.companion-row')
                    @endforeach
                </div>
                <template data-guest-template>@include('cheft-rsvp::guest.companion-row', ['index'=>'__INDEX__','row'=>[],'hasCompanions'=>false])</template>
                <noscript><p>{{ __('cheft-rsvp::ui.companion_javascript') }}</p></noscript>
                <div class="ui-form-actions rsvp-card-actions rsvp-response-actions"><x-ui.button :href="$stepUrl(1)" variant="secondary">{{ __('cheft-rsvp::ui.back') }}</x-ui.button><x-ui.button type="submit">{{ __('cheft-rsvp::ui.continue') }}</x-ui.button></div>
            </form>
        @else
            <p>{{ __('cheft-rsvp::ui.companions') }}: {{ $companions }}</p>
            <form method="POST" action="{{ route('rsvp.guest.reserve', $invitation->token) }}" data-rsvp-reservation class="ui-form-stack">
                @csrf
                <input type="hidden" name="_rsvp_wizard" value="{{ $invitation->token }}">
                <input type="hidden" name="companions" value="{{ $companions }}" data-rsvp-companions>
                <input type="hidden" name="has_companions" value="{{ $hasCompanions ? '1' : '0' }}">
                @foreach($guestRows as $index=>$row)
                    @foreach(['first_name','last_name','phone'] as $field)<input type="hidden" name="guests[{{ $index }}][{{ $field }}]" value="{{ $row[$field] ?? '' }}">@endforeach
                @endforeach
                <div class="rsvp-slots">
                    @forelse($slots as $slot)
                        @php
                            $available = $slot->capacity - $slot->reserved;
                            if ($invitation->response === 'confirmed' && $invitation->slot_id === $slot->id) $available += 1 + $invitation->companions;
                            $full = $available < 1 + $companions;
                            $selectedSlot = old('slot_id', $invitation->slot_id);
                        @endphp
                        <label @class(['rsvp-slot', 'rsvp-slot--vip' => $slot->is_vip]) data-rsvp-slot data-available="{{ $available }}">
                            <input type="radio" name="slot_id" value="{{ $slot->id }}" @checked(is_scalar($selectedSlot) && (string)$selectedSlot === (string)$slot->id) @disabled($full) required>
                            <span><strong>{{ $slot->label() }}</strong><small>{{ __('cheft-rsvp::ui.remaining') }}: {{ $available }}</small><small data-full-label @if(!$full) hidden @endif>{{ __('cheft-rsvp::ui.capacity_full') }}</small></span>
                            @if ($slot->is_vip)
                                @include('cheft-rsvp::partials.vip-badge')
                            @endif
                        </label>
                    @empty<p>{{ __('cheft-rsvp::ui.no_slots') }}</p>@endforelse
                </div>
                <div class="ui-form-actions rsvp-card-actions rsvp-response-actions"><x-ui.button :href="$stepUrl(2)" variant="secondary">{{ __('cheft-rsvp::ui.back') }}</x-ui.button><x-ui.button type="submit" :disabled="$slots->isEmpty()">{{ __('cheft-rsvp::ui.final_submit') }}</x-ui.button></div>
            </form>
        @endif
        </section>
    @endif
    @if($verified)
        @if($invitation->checkin)<x-ui.alert>{{ __('cheft-rsvp::ui.already_checked_in') }}</x-ui.alert>
        @elseif(!$editable && !$canCancel)<p role="status">{{ __('cheft-rsvp::ui.'.($invitation->event->status === 'published' ? 'deadline_passed' : 'event_closed')) }}</p>@endif
    @endif
@endif
</div>
</section>
@endsection

@push('scripts')<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/companions.js') }}" defer></script>@endpush
