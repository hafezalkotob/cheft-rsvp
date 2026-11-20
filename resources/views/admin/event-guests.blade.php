@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.manage_guests'))
@section('rsvp-content')
<x-ui.page :title="__('cheft-rsvp::ui.manage_guests')" :description="$event->title">
<x-slot:navigation>@include('cheft-rsvp::admin.invitation-navigation')</x-slot:navigation>
<x-slot:actions>
    <x-ui.button variant="secondary" data-ui-dialog-open="rsvp-followup">{{ __('cheft-rsvp::ui.followup') }}</x-ui.button>
    <x-ui.add-button data-ui-dialog-open="rsvp-guest-picker" :disabled="in_array($event->status, ['closed', 'cancelled'], true)" :aria-label="__('cheft-rsvp::ui.select_guest')" :title="__('cheft-rsvp::ui.select_guest')" />
    @can('rsvp.manage')
        <x-ui.button variant="secondary" :href="route('rsvp.admin.index')">{{ __('cheft-rsvp::ui.events') }}</x-ui.button>
    @endcan
</x-slot:actions>
<form method="GET" action="{{ route('rsvp.admin.event.guests', $event, false) }}" class="ui-form-toolbar ui-filter-bar rsvp-guests-toolbar" data-ui-ajax-filter data-ui-ajax-target="#rsvp-invitation-results">
    <div class="rsvp-guests-search">
        <x-ui.input error-bag="rsvpGuests" name="q" type="search" :label="__('cheft-rsvp::ui.search')" :value="($filters['q'] ?? null)" :old-input="false" maxlength="100" />
    </div>
    <x-ui.filter-popover :active="filled($filters['state'] ?? null) || filled($filters['club_level_id'] ?? null) || filled($filters['club_level_ids'] ?? null) || filled($filters['response'] ?? null)">
            <x-ui.select error-bag="rsvpGuests" name="state" :label="__('cheft-rsvp::ui.dispatch_status')"><option value="">{{ __('cheft-rsvp::ui.all') }}</option>@foreach(['pending','launched','answered','missing_address','attention'] as $state)<option value="{{ $state }}" @selected(($filters['state'] ?? null)===$state)>{{ __('cheft-rsvp::ui.count_'.$state) }}</option>@endforeach</x-ui.select>
            <x-ui.multi-select id="rsvp-filter-club-levels" name="club_level_ids[]" :label="__('cheft-rsvp::ui.club_level_filter')"
                :options="$levels->map(fn ($level) => ['value' => $level->id, 'label' => $level->title()])->all()"
                :selected="$filters['club_level_ids'] ?? (filled($filters['club_level_id'] ?? null) ? [$filters['club_level_id']] : [])"
                :empty-label="__('cheft-rsvp::ui.all')" />
            <x-ui.select error-bag="rsvpGuests" name="response" :label="__('cheft-rsvp::ui.response_status')">
                <option value="">{{ __('cheft-rsvp::ui.all') }}</option>
                @foreach(['pending', 'confirmed', 'declined', 'cancelled', 'not_confirmed'] as $response)
                    <option value="{{ $response }}" @selected(($filters['response'] ?? null) === $response)>{{ __('cheft-rsvp::ui.'.($response === 'not_confirmed' ? 'not_confirmed_responses' : $response)) }}</option>
                @endforeach
            </x-ui.select>
            <a class="link" href="{{ route('rsvp.admin.event.guests', $event) }}" data-ui-ajax-clear @if(!filled($filters['q'] ?? null) && !filled($filters['state'] ?? null) && !filled($filters['club_level_id'] ?? null) && !filled($filters['club_level_ids'] ?? null) && !filled($filters['response'] ?? null)) hidden @endif>{{ __('cheft-rsvp::ui.clear_filters') }}</a>
    </x-ui.filter-popover>
    <x-ui.filter-submit />
    @unless(app(\App\Services\PanelPreview\PreviewContext::class)->active())
        <x-ui.button type="submit" variant="secondary" :formaction="route('rsvp.admin.event.guests.export', $event, false)" data-ui-download>{{ __('users.export_excel') }}</x-ui.button>
    @endunless
</form>
@include('cheft-rsvp::admin.workspace-summary')
<div id="rsvp-invitation-results" class="ui-filter-results">
<x-ui.status-tabs :label="__('cheft-rsvp::ui.dispatch_status')">
@foreach($counts as $state=>$count)<a class="ui-page-tab" aria-current="{{ ($filters['state'] ?? null)===$state || ($state==='total' && !($filters['state'] ?? null)) ? 'page':'false' }}" href="{{ route('rsvp.admin.event.guests', ['event' => $event, 'state' => $state === 'total' ? null : $state] + $filters) }}">{{ __('cheft-rsvp::ui.count_'.$state) }}: {{ $count }}</a>@endforeach
</x-ui.status-tabs>
<form id="rsvp-dispatch" method="POST" action="{{ route('rsvp.admin.invitation.launch',$event) }}" class="ui-form-stack"
    data-start-url="{{ route('rsvp.admin.invitation.batch.start', $event, false) }}"
    data-batch-url="{{ route('rsvp.admin.invitation.batch', $event, false) }}"
    data-available="{{ $event->status === 'published' && $counts['pending'] ? '1' : '0' }}"
    data-selected-label="{{ __('cheft-rsvp::ui.dispatch_selected_count') }}"
    data-progress-label="{{ __('cheft-rsvp::ui.dispatch_progress') }}"
    data-error-label="{{ __('cheft-rsvp::ui.dispatch_retry') }}"
    data-complete-label="{{ __('cheft-rsvp::ui.dispatch_complete') }}"
    data-invalid-label="{{ __('cheft-rsvp::ui.select_recipients') }}">
@csrf
@include('cheft-rsvp::admin.guest-errors')
<section class="ui-detail-card rsvp-dispatch-controls">
<h2 class="ui-detail-heading">{{ __('cheft-rsvp::ui.dispatch_controls') }}</h2>
<p class="field-hint" data-rsvp-dispatch-count role="status"></p>
<x-ui.checkbox error-bag="rsvpGuests" id="all-pending" name="all_pending" value="1" :label="__('cheft-rsvp::ui.all_pending_label',['count'=>$counts['pending']])" :hint="__('cheft-rsvp::ui.all_pending_hint')" />
<x-ui.checkbox error-bag="rsvpGuests" id="launch-confirmation" name="confirmed" value="1" :label="__('cheft-rsvp::ui.launch_confirmation')" />
<div class="ui-form-actions"><x-ui.button type="submit" data-rsvp-launch :disabled="$event->status!=='published' || !$counts['pending']">{{ __('cheft-rsvp::ui.launch_selected') }}</x-ui.button></div>
<div data-rsvp-dispatch-progress role="status" aria-live="polite" hidden></div>
<progress data-rsvp-progress-bar max="1" value="0" hidden></progress>
<p class="field-error" data-rsvp-dispatch-error role="alert" hidden></p>
<details data-rsvp-failures hidden><summary>{{ __('cheft-rsvp::ui.dispatch_failures') }}</summary><ul></ul></details>
<x-ui.button variant="secondary" data-rsvp-retry hidden>{{ __('cheft-rsvp::ui.retry_dispatch') }}</x-ui.button>
<x-ui.button variant="secondary" :href="route('rsvp.admin.event.guests', ['event' => $event] + $filters, false)" data-rsvp-refresh hidden>{{ __('cheft-rsvp::ui.refresh_guests') }}</x-ui.button>
<p class="field-hint">{{ __('cheft-rsvp::ui.dispatch_batch_hint') }}</p>
</section>
<x-ui.table id="rsvp-invitation-table" class="ui-table--fit" :wrap="true" :caption="__('cheft-rsvp::ui.manage_guests')">
<x-slot:head><tr><th><x-ui.checkbox error-bag="rsvpGuests" id="rsvp-select-loaded" name="select_loaded" :label="__('cheft-rsvp::ui.select_loaded')" :hide-label="true" /></th><th>{{ __('cheft-rsvp::ui.name') }}</th><th>{{ __('cheft-rsvp::ui.invitation_methods') }}</th><th>{{ __('cheft-rsvp::ui.dispatch_status') }}</th><th>{{ __('cheft-rsvp::ui.actions') }}</th></tr></x-slot:head>
@include('cheft-rsvp::admin.invitation-rows')
</x-ui.table>
<div class="ui-form-toolbar" data-rsvp-autoload data-next="{{ $invitations->nextPageUrl() }}" data-total="{{ $invitations->total() }}"
    data-label="{{ __('cheft-rsvp::ui.loaded_invitations') }}" data-loading="{{ __('cheft-rsvp::ui.loading_guests') }}" data-retry="{{ __('cheft-rsvp::ui.retry_guests') }}">
    <p class="field-hint" role="status" data-rsvp-loaded></p>
    <p class="field-error" role="alert" data-rsvp-load-error hidden>{{ __('cheft-rsvp::ui.load_guests_failed') }}</p>
    @if($invitations->hasMorePages())<x-ui.button variant="secondary" :href="$invitations->nextPageUrl()" data-rsvp-load-more>{{ __('cheft-rsvp::ui.more_guests') }}</x-ui.button>@endif
</div>

</form>
</div>
</x-ui.page>
@include('cheft-rsvp::admin.followup-dialog')

<div @if(request('picker') === '1' || old('_guest_picker') === '1') data-rsvp-guest-reopen @endif>
<x-ui.dialog id="rsvp-guest-picker" :title="__('cheft-rsvp::ui.select_guests')">
    <form method="GET" action="{{ route('rsvp.admin.event.guests', $event) }}" class="ui-form-toolbar">
        <input type="hidden" name="picker" value="1">
        <x-ui.query-inputs :values="$filters + ['page' => $invitations->currentPage()]" />
            <x-ui.input error-bag="rsvpGuests" id="event-guests-search" name="guest_q" type="search" :label="__('cheft-rsvp::ui.search')" :value="($pickerFilters['q'] ?? null)" :old-input="false" maxlength="100" />
            @if($clubLevels->isNotEmpty())
                <x-ui.select error-bag="rsvpGuests" id="event-guests-level" name="guest_club_level_id" :label="__('cheft-rsvp::ui.club_level_filter')">
                    <option value="">{{ __('cheft-rsvp::ui.all') }}</option>
                    @foreach($clubLevels as $level)<option value="{{ $level->id }}" @selected((string)($pickerFilters['club_level_id'] ?? null) === (string)$level->id)>{{ $level->title() }}</option>@endforeach
                </x-ui.select>
            @endif
        <x-ui.filter-submit />
    </form>
    <form id="rsvp-bulk" method="POST" action="{{ route('rsvp.admin.event.guests.store', $event) }}" class="settings-form" data-rsvp-selection-limit="{{ $guestSelectionLimit }}"
        data-rsvp-match-url="{{ route('rsvp.admin.event.guests.matching', $event, false) }}"
        data-rsvp-match-query="{{ $pickerFilters['q'] ?? '' }}" data-rsvp-match-level="{{ $pickerFilters['club_level_id'] ?? '' }}"
        data-rsvp-return-url="{{ route('rsvp.admin.event.guests', ['event' => $event] + $filters) }}"
        data-rsvp-match-running="{{ __('cheft-rsvp::ui.matching_guest_running') }}"
        data-rsvp-match-complete="{{ __('cheft-rsvp::ui.matching_guest_complete') }}"
        data-rsvp-match-failed="{{ __('cheft-rsvp::ui.matching_guest_failed') }}">
        @csrf
        <input type="hidden" name="_guest_picker" value="1">
        @include('cheft-rsvp::admin.guest-errors')
        <p class="field-hint" role="status">{{ __('cheft-rsvp::ui.matching_guests', ['count' => $candidates->total()]) }}</p>
        <p class="field-hint" role="status" data-rsvp-selected-count data-label="{{ __('cheft-rsvp::ui.selected_guest_count', ['count' => ':count']) }}" hidden></p>
        <p class="field-hint" role="alert" data-rsvp-selection-limit-message hidden>{{ __('cheft-rsvp::ui.guest_selection_limit', ['limit' => $guestSelectionLimit]) }}</p>
        <p class="field-hint" role="status" data-rsvp-match-status hidden></p>
        <x-ui.table id="rsvp-guest-candidates" class="ui-table--fit" :wrap="true" :caption="__('cheft-rsvp::ui.select_guests')">
            <x-slot:head><tr>@include('cheft-rsvp::hooks.select-header', ['candidateCount' => $candidates->total()])<th>{{ __('cheft-rsvp::ui.name') }}</th><th>{{ __('cheft-rsvp::ui.mobile') }}</th></tr></x-slot:head>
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
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/guest-dispatch.js') }}" defer></script>
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/bulk.js') }}" defer></script>
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/slots.js') }}" defer></script>
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/guest-picker.js') }}" defer></script>
@endpush

@endsection
