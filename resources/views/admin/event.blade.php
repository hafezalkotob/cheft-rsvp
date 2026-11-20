@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.manage_slots'))
@section('rsvp-content')
<x-ui.page :title="__('cheft-rsvp::ui.manage_slots')" :description="$event->title">
    <x-slot:actions>
        <x-ui.add-button data-ui-dialog-open="rsvp-slot-new" :aria-label="__('cheft-rsvp::ui.add_slot')" :title="__('cheft-rsvp::ui.add_slot')" />
        <x-ui.button variant="secondary" :href="route('rsvp.admin.index')">{{ __('cheft-rsvp::ui.events') }}</x-ui.button>
    </x-slot:actions>
    <p class="field-hint">{{ __('cheft-rsvp::ui.slot_rules') }}</p>
    <x-ui.table :caption="__('cheft-rsvp::ui.slots')">
        <x-slot:head><tr>
            <th scope="col">{{ __('cheft-rsvp::ui.starts_at') }}</th>
            <th scope="col">{{ __('cheft-rsvp::ui.ends_at') }}</th>
            <th scope="col">{{ __('cheft-rsvp::ui.capacity') }}</th>
            <th scope="col">{{ __('cheft-rsvp::ui.reserved_count') }}</th>
            <th scope="col">{{ __('cheft-rsvp::ui.slot_level') }}</th>
            <th scope="col">{{ __('cheft-rsvp::ui.status') }}</th>
            <th scope="col">{{ __('users.actions') }}</th>
        </tr></x-slot:head>
        @forelse ($event->slots as $slot)
            @php($protected = $slot->has_booking_history || $slot->reserved || $slot->invitations_count || $slot->checkins_count)
            <tr>
                <td><bdi dir="ltr">{{ app(\App\Support\DatePresenter::class)->dateTime($slot->starts_at) }}</bdi></td>
                <td><bdi dir="ltr">{{ app(\App\Support\DatePresenter::class)->dateTime($slot->ends_at) }}</bdi></td>
                <td>{{ $slot->capacity }}</td><td>{{ $slot->reserved }}</td>
                <td>@if($slot->clubLevels->isNotEmpty())@foreach($slot->clubLevels as $level)<x-ui.club-level :level="$level" /> @endforeach @else{{ __('cheft-rsvp::ui.all_levels') }}@endif</td>
                <td>
                    <x-ui.badge :variant="$slot->enabled ? 'success' : 'secondary'">{{ __('cheft-rsvp::ui.'.($slot->enabled ? 'enabled' : 'disabled')) }}</x-ui.badge>
                    @if ($slot->is_vip)
                        @include('cheft-rsvp::partials.vip-badge')
                    @endif
                </td>
                <td><x-ui.row-actions>
                    <x-ui.row-action icon="edit" data-ui-dialog-open="rsvp-slot-edit-{{ $slot->id }}">{{ __('cheft-rsvp::ui.edit') }}</x-ui.row-action>
                    @unless($protected)<x-ui.delete-action :action="route('rsvp.admin.slots.destroy', [$event, $slot])" :label="__('cheft-rsvp::ui.delete_slot')" />@else<span class="field-hint">{{ __('cheft-rsvp::ui.slot_protected') }}</span>@endunless
                </x-ui.row-actions></td>
            </tr>
        @empty<tr><td colspan="7">{{ __('cheft-rsvp::ui.no_slots') }}</td></tr>@endforelse
    </x-ui.table>
    @include('cheft-rsvp::admin.event-history')
</x-ui.page>
<div class="rsvp-slot-dialogs" @if(is_string(old('_slot_form'))) data-rsvp-slot-reopen="{{ old('_slot_form') }}" @endif>
    @foreach ($event->slots as $slot)
        @php($isOldSlotForm = old('_slot_form') === 'edit-'.$slot->id)
        <x-ui.dialog :id="'rsvp-slot-edit-'.$slot->id" :title="__('cheft-rsvp::ui.edit_slot')">
            <form method="POST" action="{{ route('rsvp.admin.slots.update', [$event, $slot]) }}" class="settings-form">
                @csrf @method('PUT')
                <input type="hidden" name="_slot_form" value="edit-{{ $slot->id }}">
                @if($isOldSlotForm)<x-ui.edit-errors />@endif
                @include('cheft-rsvp::admin.slot-fields', compact('slot', 'isOldSlotForm'))
                <div class="ui-form-actions"><x-ui.button type="submit">{{ __('cheft-rsvp::ui.save') }}</x-ui.button><x-ui.button variant="secondary" data-ui-dialog-close>{{ __('accounts.cancel') }}</x-ui.button></div>
            </form>
        </x-ui.dialog>
    @endforeach
    <x-ui.dialog id="rsvp-slot-new" :title="__('cheft-rsvp::ui.add_slot')">
        <form method="POST" action="{{ route('rsvp.admin.slots.store', $event) }}" class="settings-form">
            @csrf
            <input type="hidden" name="_slot_form" value="new">
            @if(old('_slot_form') === 'new')<x-ui.edit-errors />@endif
            @include('cheft-rsvp::admin.slot-fields', ['slot' => null, 'isOldSlotForm' => old('_slot_form') === 'new'])
            <div class="ui-form-actions"><x-ui.button type="submit">{{ __('cheft-rsvp::ui.add_slot') }}</x-ui.button><x-ui.button variant="secondary" data-ui-dialog-close>{{ __('accounts.cancel') }}</x-ui.button></div>
        </form>
    </x-ui.dialog>
</div>
@push('scripts')<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/slots.js') }}" defer></script>@endpush
@endsection
