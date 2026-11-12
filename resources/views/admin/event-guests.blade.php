@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.manage_guests'))
@section('rsvp-content')
<x-ui.page :title="__('cheft-rsvp::ui.manage_guests')" :description="$event->title">
<x-slot:navigation>@include('cheft-rsvp::admin.invitation-navigation')</x-slot:navigation>
<x-slot:actions>
    <x-ui.add-button data-ui-dialog-open="rsvp-guest-picker" :disabled="$event->status === 'closed'" :aria-label="__('cheft-rsvp::ui.select_guest')" :title="__('cheft-rsvp::ui.select_guest')" />
    @can('rsvp.manage')
        <x-ui.button variant="secondary" :href="route('rsvp.admin.index')">{{ __('cheft-rsvp::ui.events') }}</x-ui.button>
    @endcan
</x-slot:actions>
<form method="GET" action="{{ route('rsvp.admin.event.guests', $event) }}" class="ui-form-toolbar ui-filter-bar rsvp-guests-toolbar" data-ui-ajax-filter data-ui-ajax-target="#rsvp-invitation-results">
    <div class="rsvp-guests-search">
        <x-ui.input name="q" type="search" :label="__('cheft-rsvp::ui.search')" :value="($filters['q'] ?? null)" :old-input="false" maxlength="100" />
    </div>
    <x-ui.filter-popover :active="filled($filters['state'] ?? null) || filled($filters['club_level_id'] ?? null)">
            <x-ui.select name="state" :label="__('cheft-rsvp::ui.dispatch_status')"><option value="">{{ __('cheft-rsvp::ui.all') }}</option>@foreach(['pending','launched','answered','missing_address','attention'] as $state)<option value="{{ $state }}" @selected(($filters['state'] ?? null)===$state)>{{ __('cheft-rsvp::ui.count_'.$state) }}</option>@endforeach</x-ui.select>
            <x-ui.select name="club_level_id" :label="__('cheft-rsvp::ui.club_level_filter')"><option value="">{{ __('cheft-rsvp::ui.all') }}</option>@foreach($levels as $level)<option value="{{ $level->id }}" @selected((string)($filters['club_level_id'] ?? null)===(string)$level->id)>{{ $level->title() }}</option>@endforeach</x-ui.select>
            <a class="link" href="{{ route('rsvp.admin.event.guests', $event) }}" data-ui-ajax-clear @if(!filled($filters['q'] ?? null) && !filled($filters['state'] ?? null) && !filled($filters['club_level_id'] ?? null)) hidden @endif>{{ __('cheft-rsvp::ui.clear_filters') }}</a>
    </x-ui.filter-popover>
    <x-ui.filter-submit />
</form>
<div id="rsvp-invitation-results" class="ui-filter-results">
<x-ui.status-tabs :label="__('cheft-rsvp::ui.dispatch_status')">
@foreach($counts as $state=>$count)<a class="ui-page-tab" aria-current="{{ ($filters['state'] ?? null)===$state || ($state==='total' && !($filters['state'] ?? null)) ? 'page':'false' }}" href="{{ route('rsvp.admin.event.guests', ['event' => $event, 'state' => $state === 'total' ? null : $state] + $filters) }}">{{ __('cheft-rsvp::ui.count_'.$state) }}: {{ $count }}</a>@endforeach
</x-ui.status-tabs>
<form method="POST" action="{{ route('rsvp.admin.invitation.launch',$event) }}" class="ui-form-stack">
@csrf <x-ui.edit-errors />
<x-ui.table class="ui-table--fit" :wrap="true" :caption="__('cheft-rsvp::ui.manage_guests')">
<x-slot:head><tr><th>{{ __('cheft-rsvp::ui.select_recipient') }}</th><th>{{ __('cheft-rsvp::ui.name') }}</th><th>{{ __('cheft-rsvp::ui.invitation_methods') }}</th><th>{{ __('cheft-rsvp::ui.dispatch_status') }}</th><th>{{ __('cheft-rsvp::ui.actions') }}</th></tr></x-slot:head>
@forelse($invitations as $i)
@php
$allowed=$i->eligible() && app(\Hafezalkotob\CheftRsvp\Services\EventAudience::class)->allows($event,(int)$i->guest_id);
$methods=$i->invitation_methods ?: ($i->launched_at ? [$i->invitation_method] : app(\Hafezalkotob\CheftRsvp\Services\EventAudience::class)->methods($event,(int)$i->guest_id));
$shipment=$shipments->get($i->id);
@endphp
<tr><td>@if(!$i->launched_at && $allowed && $i->response==='pending')
<x-ui.checkbox :id="'recipient-'.$i->id" name="invitation_ids[]" :value="$i->id" :label="$i->guest_name" :hide-label="true" :checked="in_array($i->id,old('invitation_ids',[]))" />@endif</td>
<td>@if($i->guest)<x-ui.user-name :user="$i->guest" />@else {{ $i->guest_name }}@endif<br><bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($i->mobile) }}</bdi><br>{{ $i->guest?->clubMembership?->level?->title() }}</td>
<td>@if(!$i->launched_at && $allowed && $i->response==='pending')
<input type="hidden" name="methods_present[{{ $i->id }}]" value="1">
@foreach($methodDefinitions as $key=>$definition)<x-ui.checkbox :id="'recipient-'.$i->id.'-'.$key" :name="'methods['.$i->id.'][]'" :value="$key" :label="__($definition['label'])" :checked="in_array($key,old('methods.'.$i->id,$methods))" />@endforeach
<details><summary>{{ __('cheft-rsvp::ui.destination') }}</summary><x-ui.select :id="'address-'.$i->id" :name="'addresses['.$i->id.']'" :label="__('cheft-rsvp::ui.destination')"><option value="">{{ __('cheft-rsvp::ui.default') }}</option>@foreach(($i->guest?->postalAddresses ?? collect()) as $address)<option value="{{ $address->id }}" @selected((string)old('addresses.'.$i->id)===(string)$address->id)>{{ $address->title }} — {{ $address->address }}</option>@endforeach</x-ui.select></details>
@if(in_array('printed',$methods) && (!$i->guest || $i->guest->postalAddresses->isEmpty()))<p class="field-error">{{ __('cheft-rsvp::ui.address_required') }}</p>@endif
@else @foreach($methods as $method)<p>{{ __($methodDefinitions[$method]['label']??'cheft-rsvp::ui.'.$method) }}</p>@endforeach @endif
@if(in_array('digital',$methods) && !$i->guest?->email_verified_at)<p class="field-hint">{{ __('cheft-rsvp::ui.email_omitted') }}</p>@endif</td>
<td>{{ __('cheft-rsvp::ui.'.($i->launched_at?'launch_done':($i->response!=='pending'?'already_answered':($allowed?'launch_pending':'not_eligible')))) }}
@if($shipment)<br>{{ __('cheft-dispatch::ui.'.$shipment->status) }}@can('dispatch.view')<br><a class="link" href="{{ route('dispatch.show',$shipment) }}">{{ __('cheft-rsvp::ui.shipment') }} #{{ $shipment->id }}</a>@endcan @endif
@if($message=$i->messages->first())<br>{{ __('cheft-rsvp::ui.latest_message') }}: {{ $message->smsLog ? __('sms.statuses.'.$message->deliveryStatus()) : __('cheft-rsvp::ui.'.$message->status) }}@endif</td>
<td>
    <x-ui.row-actions>
        <x-ui.row-action icon="eye" :href="route('rsvp.admin.invitation.history', [$event, $i])">
            {{ __('cheft-rsvp::ui.history') }}
        </x-ui.row-action>
    </x-ui.row-actions>
</td></tr>
@empty<tr><td colspan="5">{{ __('cheft-rsvp::ui.empty') }}</td></tr>@endforelse
</x-ui.table>
<x-ui.checkbox id="all-pending" name="all_pending" value="1" :label="__('cheft-rsvp::ui.all_pending_label',['count'=>$counts['pending']])" :hint="__('cheft-rsvp::ui.all_pending_hint')" />
<x-ui.checkbox id="launch-confirmation" name="confirmed" value="1" :label="__('cheft-rsvp::ui.launch_confirmation')" />
<div class="ui-form-actions"><x-ui.button type="submit" :disabled="$event->status!=='published' || !$counts['pending']">{{ __('cheft-rsvp::ui.launch_selected') }}</x-ui.button></div>
</form><x-ui.pagination :paginator="$invitations" />
</div>
</x-ui.page>

<div @if(request('picker') === '1' || old('_guest_picker') === '1') data-rsvp-guest-reopen @endif>
<x-ui.dialog id="rsvp-guest-picker" :title="__('cheft-rsvp::ui.select_guests')">
    <form method="GET" action="{{ route('rsvp.admin.event.guests', $event) }}" class="ui-form-toolbar">
        <input type="hidden" name="picker" value="1">
        <x-ui.query-inputs :values="$filters + ['page' => $invitations->currentPage()]" />
            <x-ui.input id="event-guests-search" name="guest_q" type="search" :label="__('cheft-rsvp::ui.search')" :value="($pickerFilters['q'] ?? null)" :old-input="false" maxlength="100" />
            @if($clubLevels->isNotEmpty())
                <x-ui.select id="event-guests-level" name="guest_club_level_id" :label="__('cheft-rsvp::ui.club_level_filter')">
                    <option value="">{{ __('cheft-rsvp::ui.all') }}</option>
                    @foreach($clubLevels as $level)<option value="{{ $level->id }}" @selected((string)($pickerFilters['club_level_id'] ?? null) === (string)$level->id)>{{ $level->title() }}</option>@endforeach
                </x-ui.select>
            @endif
        <x-ui.filter-submit />
    </form>
    <form id="rsvp-bulk" method="POST" action="{{ route('rsvp.admin.event.guests.store', $event) }}" class="settings-form" data-rsvp-selection-limit="{{ $guestSelectionLimit }}"
        data-rsvp-match-url="{{ route('rsvp.admin.event.guests.matching', $event) }}"
        data-rsvp-match-query="{{ $pickerFilters['q'] ?? '' }}" data-rsvp-match-level="{{ $pickerFilters['club_level_id'] ?? '' }}"
        data-rsvp-return-url="{{ route('rsvp.admin.event.guests', ['event' => $event] + $filters) }}"
        data-rsvp-match-running="{{ __('cheft-rsvp::ui.matching_guest_running') }}"
        data-rsvp-match-complete="{{ __('cheft-rsvp::ui.matching_guest_complete') }}"
        data-rsvp-match-failed="{{ __('cheft-rsvp::ui.matching_guest_failed') }}">
        @csrf
        <input type="hidden" name="_guest_picker" value="1">
        <x-ui.edit-errors />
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
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/bulk.js') }}" defer></script>
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/slots.js') }}" defer></script>
<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/guest-picker.js') }}" defer></script>
@endpush

@endsection
