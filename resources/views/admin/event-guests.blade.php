@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.manage_guests'))
@section('rsvp-content')
<x-ui.page :title="__('cheft-rsvp::ui.manage_guests')" :description="$event->title">
    <x-slot:navigation>@include('cheft-rsvp::admin.invitation-navigation')</x-slot:navigation>
    <x-slot:actions>
    <x-ui.button data-ui-dialog-open="rsvp-guest-picker" :disabled="$event->status === 'closed'">{{ __('cheft-rsvp::ui.select_guest') }}</x-ui.button></x-slot:actions>
    <x-ui.table class="ui-table--fit" :wrap="true" :caption="__('cheft-rsvp::ui.manage_guests')">
        <x-slot:head><tr><th>{{ __('cheft-rsvp::ui.name') }}</th><th>{{ __('cheft-rsvp::ui.mobile') }}</th><th>{{ __('cheft-rsvp::ui.club_level_filter') }}</th></tr></x-slot:head>
        @forelse($guests as $guest)
            <tr><td><x-ui.user-name :user="$guest" /></td><td><bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($guest->mobile) }}</bdi></td><td>@if($guest->clubMembership?->level)<x-ui.club-level :level="$guest->clubMembership->level" />@endif</td></tr>
        @empty<tr><td colspan="3">{{ __('cheft-rsvp::ui.empty') }}</td></tr>@endforelse
    </x-ui.table>
    <x-ui.pagination :paginator="$guests" />
</x-ui.page>
<div @if(request('picker') === '1' || old('_guest_picker') === '1') data-rsvp-guest-reopen @endif>
<x-ui.dialog id="rsvp-guest-picker" :title="__('cheft-rsvp::ui.select_guests')">
    <form method="GET" action="{{ route('rsvp.admin.event.guests', $event) }}" class="ui-form-toolbar">
        <input type="hidden" name="picker" value="1">
            <x-ui.input id="event-guests-search" name="q" type="search" :label="__('cheft-rsvp::ui.search')" :value="request('q')" :old-input="false" maxlength="100" />
            @if($clubLevels->isNotEmpty())
                <x-ui.select id="event-guests-level" name="club_level_id" :label="__('cheft-rsvp::ui.club_level_filter')">
                    <option value="">{{ __('cheft-rsvp::ui.all') }}</option>
                    @foreach($clubLevels as $level)<option value="{{ $level->id }}" @selected((string)request('club_level_id') === (string)$level->id)>{{ $level->title() }}</option>@endforeach
                </x-ui.select>
            @endif
        <x-ui.button type="submit" variant="secondary">{{ __('cheft-rsvp::ui.filter') }}</x-ui.button>
    </form>
    <form id="rsvp-bulk" method="POST" action="{{ route('rsvp.admin.event.guests.store', $event) }}" class="settings-form" data-rsvp-selection-limit="{{ $guestSelectionLimit }}">
        @csrf
        <input type="hidden" name="_guest_picker" value="1">
        <x-ui.edit-errors />
        <p class="field-hint" role="status">{{ __('cheft-rsvp::ui.matching_guests', ['count' => $candidates->total()]) }}</p>
        @if($candidates->total() > 0 && $event->status !== 'closed' && ! $event->response_deadline?->isPast())
            <div data-rsvp-match-all hidden
                data-url="{{ route('rsvp.admin.event.guests.matching', $event) }}"
                data-query="{{ request('q') }}" data-level="{{ request('club_level_id') }}"
                data-running="{{ __('cheft-rsvp::ui.matching_guest_running') }}"
                data-complete="{{ __('cheft-rsvp::ui.matching_guest_complete') }}"
                data-failed="{{ __('cheft-rsvp::ui.matching_guest_failed') }}">
                <label><input type="checkbox" data-rsvp-match-toggle> {{ __('cheft-rsvp::ui.select_all_matching_guests', ['count' => $candidates->total()]) }}</label>
                <p class="field-hint" role="status" data-rsvp-match-status hidden></p>
                <a href="{{ route('rsvp.admin.event.guests', ['event' => $event] + request()->only('q', 'club_level_id')) }}" data-rsvp-match-refresh hidden>{{ __('cheft-rsvp::ui.refresh_guest_list') }}</a>
            </div>
        @endif
        <p class="field-hint" role="status" data-rsvp-selected-count data-label="{{ __('cheft-rsvp::ui.selected_guest_count', ['count' => ':count']) }}" hidden></p>
        <p class="field-hint" role="alert" data-rsvp-selection-limit-message hidden>{{ __('cheft-rsvp::ui.guest_selection_limit', ['limit' => $guestSelectionLimit]) }}</p>
        <x-ui.table id="rsvp-guest-candidates" class="ui-table--fit" :wrap="true" :caption="__('cheft-rsvp::ui.select_guests')">
            <x-slot:head><tr>@include('cheft-rsvp::hooks.select-header')<th>{{ __('cheft-rsvp::ui.name') }}</th><th>{{ __('cheft-rsvp::ui.mobile') }}</th></tr></x-slot:head>
            @forelse($candidates as $guest)
                <tr><td><input type="checkbox" name="guest_ids[]" form="rsvp-bulk" value="{{ $guest->id }}" aria-label="{{ __('cheft-rsvp::ui.select') }} {{ $guest->displayName() }}"></td><td><x-ui.user-name :user="$guest" /></td><td><bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($guest->mobile) }}</bdi></td></tr>
            @empty<tr><td colspan="3">{{ __('cheft-rsvp::ui.empty') }}</td></tr>@endforelse
        </x-ui.table>
        <x-ui.pagination id="rsvp-picker-pagination" :paginator="$candidates" />
        <div data-rsvp-lazy-config data-loading="{{ __('cheft-rsvp::ui.loading_guests') }}" data-retry="{{ __('cheft-rsvp::ui.retry_guests') }}" hidden></div>
        <div class="ui-form-actions"><x-ui.button type="submit" :disabled="$event->status === 'closed'">{{ __('cheft-rsvp::ui.add_selected') }}</x-ui.button><x-ui.button variant="secondary" data-ui-dialog-close>{{ __('accounts.cancel') }}</x-ui.button></div>
    </form>
</x-ui.dialog>
</div>
@push('scripts')
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/bulk.js') }}" defer></script>
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/slots.js') }}" defer></script>
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/guest-picker.js') }}" defer></script>
@endpush
@endsection
