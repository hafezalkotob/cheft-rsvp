@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.manage_users'))
@section('rsvp-content')
<x-ui.page :title="__('cheft-rsvp::ui.manage_users')" :description="$event->title">
    <x-slot:actions>
    @can('rsvp.manage')<x-ui.button variant="secondary" :href="route('rsvp.admin.invitation.plan',$event)">{{ __('cheft-rsvp::ui.invitation_plan') }}</x-ui.button>@endcan
    <x-ui.button variant="secondary" :href="route('rsvp.admin.invitation.preview',$event)">{{ __('cheft-rsvp::ui.dispatch_preview') }}</x-ui.button>
    <x-ui.button data-ui-dialog-open="rsvp-user-picker" :disabled="$event->status === 'closed'">{{ __('cheft-rsvp::ui.select_user') }}</x-ui.button></x-slot:actions>
    <x-ui.table class="ui-table--fit ui-table--scroll" :caption="__('cheft-rsvp::ui.manage_users')">
        <x-slot:head><tr><th>{{ __('cheft-rsvp::ui.name') }}</th><th>{{ __('cheft-rsvp::ui.mobile') }}</th><th>{{ __('cheft-rsvp::ui.club_level_filter') }}</th></tr></x-slot:head>
        @forelse($users as $user)
            <tr><td><x-ui.user-name :user="$user" /></td><td><bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($user->mobile) }}</bdi></td><td>@if($user->clubMembership?->level)<x-ui.club-level :level="$user->clubMembership->level" />@endif</td></tr>
        @empty<tr><td colspan="3">{{ __('cheft-rsvp::ui.empty') }}</td></tr>@endforelse
    </x-ui.table>
    <x-ui.pagination :paginator="$users" />
</x-ui.page>
<div @if(request('picker') === '1' || old('_user_picker') === '1') data-rsvp-user-reopen @endif>
<x-ui.dialog id="rsvp-user-picker" :title="__('cheft-rsvp::ui.select_users')">
    <form method="GET" action="{{ route('rsvp.admin.event.users', $event) }}" class="ui-form-toolbar">
        <input type="hidden" name="picker" value="1">
            <x-ui.input id="event-users-search" name="q" type="search" :label="__('cheft-rsvp::ui.search')" :value="request('q')" :old-input="false" maxlength="100" />
            @if($clubLevels->isNotEmpty())
                <x-ui.select id="event-users-level" name="club_level_id" :label="__('cheft-rsvp::ui.club_level_filter')">
                    <option value="">{{ __('cheft-rsvp::ui.all') }}</option>
                    @foreach($clubLevels as $level)<option value="{{ $level->id }}" @selected((string)request('club_level_id') === (string)$level->id)>{{ $level->title() }}</option>@endforeach
                </x-ui.select>
            @endif
        <x-ui.button type="submit" variant="secondary">{{ __('cheft-rsvp::ui.filter') }}</x-ui.button>
    </form>
    <form id="rsvp-bulk" method="POST" action="{{ route('rsvp.admin.event.users.store', $event) }}" class="settings-form">
        @csrf
        <input type="hidden" name="_user_picker" value="1">
        <x-ui.edit-errors />
        <p class="field-hint" role="status">{{ __('cheft-rsvp::ui.matching_users', ['count' => $candidates->total()]) }}</p>
        <x-ui.table id="rsvp-user-candidates" class="ui-table--fit ui-table--scroll" :caption="__('cheft-rsvp::ui.select_users')">
            <x-slot:head><tr>@include('cheft-rsvp::hooks.select-header')<th>{{ __('cheft-rsvp::ui.name') }}</th><th>{{ __('cheft-rsvp::ui.mobile') }}</th></tr></x-slot:head>
            @forelse($candidates as $user)
                <tr><td><input type="checkbox" name="user_ids[]" form="rsvp-bulk" value="{{ $user->id }}" aria-label="{{ __('cheft-rsvp::ui.select') }} {{ $user->displayName() }}"></td><td><x-ui.user-name :user="$user" /></td><td><bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($user->mobile) }}</bdi></td></tr>
            @empty<tr><td colspan="3">{{ __('cheft-rsvp::ui.empty') }}</td></tr>@endforelse
        </x-ui.table>
        <x-ui.pagination id="rsvp-picker-pagination" :paginator="$candidates" />
        <div data-rsvp-lazy-config data-loading="{{ __('cheft-rsvp::ui.loading_users') }}" data-retry="{{ __('cheft-rsvp::ui.retry_users') }}" hidden></div>
        <div class="ui-form-actions"><x-ui.button type="submit" :disabled="$event->status === 'closed'">{{ __('cheft-rsvp::ui.add_selected') }}</x-ui.button><x-ui.button variant="secondary" data-ui-dialog-close>{{ __('accounts.cancel') }}</x-ui.button></div>
    </form>
</x-ui.dialog>
</div>
@push('scripts')
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/bulk.js') }}" defer></script>
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/slots.js') }}" defer></script>
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/user-picker.js') }}" defer></script>
@endpush
@endsection
