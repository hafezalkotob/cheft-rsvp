@extends('account.layouts.account')

@section('title', __('cheft-rsvp::ui.my_invitations'))

@push('styles')
    <link
        rel="stylesheet"
        href="{{ asset('vendor/cheft-rsvp/rsvp.css') }}"
    >
@endpush

@section('content')
    <x-ui.page :title="__('cheft-rsvp::ui.my_invitations')">
        @include('cheft-rsvp::partials.alerts')

        <div class="rsvp-my-invitations">
            @forelse ($invitations as $invitation)
                <article class="rsvp-invitation-item">
                    <h2>{{ $invitation->event->title }}</h2>

                    <p>
                        {{ __('cheft-rsvp::ui.'.$invitation->response) }}

                        @if ($invitation->slot)
                            · {{ $invitation->slot->label() }}
                        @endif
                    </p>

                    <form
                        method="POST"
                        action="{{ route('rsvp.mine.open', $invitation) }}"
                        target="_blank"
                        rel="noopener"
                    >
                        @csrf

                        <x-ui.button type="submit" variant="secondary">
                            {{ __('cheft-rsvp::ui.view_card') }}
                        </x-ui.button>
                    </form>
                </article>
            @empty
                <p>{{ __('cheft-rsvp::ui.empty') }}</p>
            @endforelse
        </div>

        <x-ui.pagination :paginator="$invitations" />
    </x-ui.page>
@endsection