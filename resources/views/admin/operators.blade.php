@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.reception_people'))

@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.reception_people')" :description="$event->title">
        <x-slot:actions>
            <x-ui.button :href="route('rsvp.admin.index')" variant="secondary">{{ __('cheft-rsvp::ui.events') }}</x-ui.button>
        </x-slot:actions>
        <x-slot:navigation>@include('cheft-rsvp::admin.invitation-navigation')</x-slot:navigation>

        <p class="field-hint">{{ __('cheft-rsvp::ui.event_reception_team_hint') }}</p>
        <x-ui.table :caption="__('cheft-rsvp::ui.reception_people')">
            <x-slot:head><tr><th>{{ __('cheft-rsvp::ui.reception_operator') }}</th><th>{{ __('cheft-rsvp::ui.mobile') }}</th><th>{{ __('users.actions') }}</th></tr></x-slot:head>
            @forelse($operators as $operator)
                <tr>
                    <td>{{ $operator->displayName() }} @if($operator->trashed() || $operator->isRestricted())<x-ui.badge variant="danger">{{ __('cheft-rsvp::ui.operator_unavailable') }}</x-ui.badge>@endif</td>
                    <td dir="ltr">{{ \App\Support\MobileNumber::display($operator->mobile) }}</td>
                    <td>
                        <form method="POST" action="{{ route('rsvp.admin.operators.destroy', [$event, $operator->id]) }}">
                            @csrf @method('DELETE')
                            <input type="hidden" name="q" value="{{ $q }}">
                            <x-ui.button type="submit" variant="danger">{{ __('cheft-rsvp::ui.remove_from_event') }}</x-ui.button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="3">{{ __('cheft-rsvp::ui.reception_team_empty') }}</td></tr>
            @endforelse
        </x-ui.table>

        <form method="GET" action="{{ route('rsvp.admin.operators.index', $event, false) }}" class="ui-form-toolbar ui-filter-bar" data-ui-ajax-filter data-ui-ajax-target="#rsvp-operator-results">
            <x-ui.input id="event-operator-search" type="search" name="q" :label="__('cheft-rsvp::ui.reception_operator_search')" :value="$q" :old-input="false" maxlength="100" autocomplete="off" />
            <x-ui.button type="submit" variant="secondary">{{ __('cheft-rsvp::ui.search') }}</x-ui.button>
        </form>
        <div id="rsvp-operator-results" aria-live="polite">
            @if($q === '')
                <p class="field-hint">{{ __('cheft-rsvp::ui.reception_people_empty') }}</p>
            @else
                <p class="field-hint">{{ __('cheft-rsvp::ui.event_operator_search_hint') }}</p>
                <x-ui.table :caption="__('cheft-rsvp::ui.reception_operator_search')">
                    <x-slot:head><tr><th>{{ __('cheft-rsvp::ui.reception_operator') }}</th><th>{{ __('cheft-rsvp::ui.mobile') }}</th><th>{{ __('users.actions') }}</th></tr></x-slot:head>
                    @forelse($candidates as $candidate)
                        <tr>
                            <td>{{ $candidate->displayName() }}</td>
                            <td dir="ltr">{{ \App\Support\MobileNumber::display($candidate->mobile) }}</td>
                            <td>
                                <form method="POST" action="{{ route('rsvp.admin.operators.store', $event) }}">
                                    @csrf
                                    <input type="hidden" name="user_id" value="{{ $candidate->id }}">
                                    <input type="hidden" name="q" value="{{ $q }}">
                                    <x-ui.button type="submit" variant="secondary">{{ __('cheft-rsvp::ui.add_to_event') }}</x-ui.button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3">{{ __('cheft-rsvp::ui.empty') }}</td></tr>
                    @endforelse
                </x-ui.table>
            @endif
        </div>
    </x-ui.page>
@endsection
