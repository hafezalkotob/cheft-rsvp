@extends('cheft-rsvp::layouts.guest')
@section('title', $event->title)
@section('rsvp-content')
<section class="ui-page rsvp-response-card"><div class="ui-page-content">
    <p class="rsvp-description">{{ $event->description }}</p>
    @if($event->restrict_club_levels)
        <p>{{ __('cheft-rsvp::ui.allowed_levels') }}</p>
        @foreach($event->clubLevels as $level)<x-ui.club-level :level="$level" />@endforeach
    @endif
    <div class="ui-form-actions">
        @guest
            <form method="POST" action="{{ route('rsvp.event.login', $event) }}">@csrf<x-ui.button type="submit">{{ __('cheft-rsvp::ui.login_to_respond') }}</x-ui.button></form>
        @else
            @if(!$levelAllowed)
                <x-ui.alert>{{ __('cheft-rsvp::ui.event_level_mismatch') }}</x-ui.alert>
                @if($upgradeParameters)
                    <x-ui.button :href="route('panel.club.checkout', $upgradeParameters + ['return_to' => route('rsvp.event.show', $event, false)])">{{ __('cheft-rsvp::ui.upgrade_continue') }}</x-ui.button>
                @endif
            @elseif($event->invitation_mode === 'automatic')
                <form method="POST" action="{{ route('rsvp.event.join', $event) }}">@csrf<x-ui.button type="submit">{{ __('cheft-rsvp::ui.join_event') }}</x-ui.button></form>
            @else
                <p>{{ __('cheft-rsvp::ui.manual_invitation_required') }}</p>
            @endif
        @endguest
    </div>
</div></section>
@endsection
