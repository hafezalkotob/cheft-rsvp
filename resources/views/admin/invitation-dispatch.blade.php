
@extends('cheft-rsvp::layouts.panel')
@section('rsvp-content')
<x-ui.page :title="__('cheft-rsvp::ui.dispatch_preview')" :description="$event->title">
<x-slot:actions><x-ui.button variant="secondary" :href="route('rsvp.admin.event.users',$event)">{{ __('cheft-rsvp::ui.manage_users') }}</x-ui.button>
@can('rsvp.manage')<x-ui.button variant="secondary" :href="route('rsvp.admin.invitation.plan',$event)">{{ __('cheft-rsvp::ui.invitation_plan') }}</x-ui.button>
@endcan
@can('dispatch.view')<x-ui.button variant="secondary" :href="route('dispatch.batches')">{{ __('cheft-rsvp::ui.manage_dispatch') }}</x-ui.button>
@endcan</x-slot:actions>
<p class="field-hint">{{ __('cheft-rsvp::ui.plan_hint') }} {{ __('cheft-rsvp::ui.printed_hint') }}</p>
<form method="POST" action="{{ route('rsvp.admin.invitation.launch',$event) }}" class="ui-form-stack">
@csrf
<x-ui.table :caption="__('cheft-rsvp::ui.title')" class="ui-table--fit"><x-slot:head><tr><th>{{ __('cheft-rsvp::ui.select_recipient') }}</th><th>{{ __('cheft-rsvp::ui.name') }}</th><th>{{ __('cheft-rsvp::ui.club_level_filter') }}</th><th>{{ __('cheft-rsvp::ui.invitation_method') }}</th><th>{{ __('cheft-rsvp::ui.destination') }}</th><th>{{ __('cheft-rsvp::ui.dispatch_status') }}</th><th>{{ __('cheft-rsvp::ui.messages_status') }}</th></tr></x-slot:head>
@foreach($invitations as $i)
@php
$allowed=$i->eligible() && app(\Hafezalkotob\CheftRsvp\Services\EventAudience::class)->allows($event,(int)$i->user_id);
$method=$i->invitation_method ?? app(\Hafezalkotob\CheftRsvp\Services\EventAudience::class)->method($event,(int)$i->user_id);
$shipment=$shipments->get($i->id);
@endphp
<tr><td>
@if(!$i->launched_at && $allowed && $i->response==='pending')<input type="checkbox" name="invitation_ids[]" value="{{ $i->id }}" aria-label="{{ ($i->user?->displayName() ?? $i->guest_name) }}">
@endif</td>
<td>@if($i->user)<x-ui.user-name :user="$i->user" />
@else {{ $i->guest_name }}
@endif<br><bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($i->mobile) }}</bdi></td><td>{{ $i->user?->clubMembership?->level?->title() }}</td>
<td>
@if($i->launched_at){{ __('cheft-rsvp::ui.'.$method) }}
@else<x-ui.select :id="'send-method-'.$i->id" :name="'methods['.$i->id.']'" :label="__('cheft-rsvp::ui.invitation_method')">
@foreach(['printed','digital','sms'] as $choice)<option value="{{ $choice }}"
@selected(old('methods.'.$i->id,$method)===$choice)>{{ __('cheft-rsvp::ui.'.$choice) }}</option>
@endforeach</x-ui.select>
@endif</td>
<td>
@if(!$i->launched_at)<x-ui.select :id="'send-address-'.$i->id" :name="'addresses['.$i->id.']'" :label="__('cheft-rsvp::ui.destination')"><option value="">{{ __('cheft-rsvp::ui.default') }}</option>
@foreach(($i->user?->postalAddresses ?? collect()) as $address)<option value="{{ $address->id }}"
@selected((string)old('addresses.'.$i->id)===(string)$address->id)>{{ $address->title }} — {{ $address->address }}</option>
@endforeach</x-ui.select>
@if((!$i->user || $i->user->postalAddresses->isEmpty()))<p class="field-hint">{{ __('cheft-rsvp::ui.no_address') }}</p>
@endif
@elseif($shipment){{ $shipment->address_snapshot['address'] ?? '' }}
@endif</td>
<td>{{ __('cheft-rsvp::ui.'.($i->launched_at?'launch_done':($i->response!=='pending'?'already_answered':($allowed?'launch_pending':'not_eligible')))) }}
@if($shipment)<br>
@can('dispatch.view')<a class="link" href="{{ route('dispatch.show',$shipment) }}">{{ __('cheft-rsvp::ui.shipment') }} #{{ $shipment->id }}</a>
@endcan <br>{{ __('cheft-dispatch::ui.'.$shipment->status) }}
@endif</td>
<td>
@if($message=$i->messages->first()){{ __('cheft-rsvp::ui.'.$message->status) }}
@if($message->available_at)<br>{{ __('cheft-rsvp::ui.due_at') }}: {{ app(\App\Support\DatePresenter::class)->dateTime($message->available_at) }}
@endif
@else {{ __('cheft-rsvp::ui.no_message') }}
@endif</td></tr>
@endforeach
</x-ui.table>
<x-ui.checkbox id="launch-confirmation" name="confirmed" value="1" :label="__('cheft-rsvp::ui.launch_confirmation')" />
<div class="ui-form-actions"><x-ui.button type="submit" :disabled="$event->status!=='published'">{{ __('cheft-rsvp::ui.launch_selected') }}</x-ui.button></div>
</form><x-ui.pagination :paginator="$invitations" />
</x-ui.page>
@endsection
