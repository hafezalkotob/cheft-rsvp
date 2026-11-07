@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.my_invitations'))
@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.my_invitations')">
        @php($invitations = $sectionData['invitations'])
        <div class="ui-record-grid rsvp-invitation-grid">
            @forelse ($invitations as $invitation)
                <article class="ui-record-card rsvp-invitation-card" aria-labelledby="rsvp-invitation-{{ $invitation->id }}">
                    <div class="rsvp-invitation-heading">
                        <h2 id="rsvp-invitation-{{ $invitation->id }}">{{ $invitation->event->title }}</h2>
                        <x-ui.badge :variant="match ($invitation->response) { 'confirmed' => 'success', 'pending' => 'warning', default => 'secondary' }">
                            {{ __('cheft-rsvp::ui.'.$invitation->response) }}
                        </x-ui.badge>
                    </div>
                    @if (filled($invitation->event->venue))
                        <p class="rsvp-invitation-venue">
                            <x-ui.icon name="location" />
                            <span>{{ $invitation->event->venue }}</span>
                        </p>
                    @endif
                    <form method="POST" action="{{ route('rsvp.mine.open', $invitation) }}" class="rsvp-invitation-action">
                        @csrf
                        <x-ui.button type="submit" :variant="$invitation->response === 'pending' ? 'primary' : 'secondary'">
                            {{ __('cheft-rsvp::ui.'.($invitation->response === 'confirmed' ? 'view_card' : 'respond_invitation')) }}
                        </x-ui.button>
                    </form>
                </article>
            @empty
                <p class="ui-empty">{{ __('cheft-rsvp::ui.empty') }}</p>
            @endforelse
        </div>
        <x-ui.pagination :paginator="$invitations" />
    </x-ui.page>
@endsection
