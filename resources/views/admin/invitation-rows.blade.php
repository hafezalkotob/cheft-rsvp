@forelse($invitations as $i)
@php
$allowed=$i->eligible() && ($rowAudience[$i->guest_id]['allowed'] ?? false);
$methods=$i->invitation_methods ?: ($i->launched_at ? [$i->invitation_method] : ($rowAudience[$i->guest_id]['methods'] ?? []));
$shipment=$shipments->get($i->id);
@endphp
<tr data-rsvp-invitation-id="{{ $i->id }}"><td>@if(!$i->launched_at && $allowed && $i->response==='pending')
<x-ui.checkbox error-bag="rsvpGuests" :id="'recipient-'.$i->id" name="invitation_ids[]" :value="$i->id" :label="$i->guest_name" :hide-label="true" :checked="in_array($i->id,old('invitation_ids',[]))" />@endif</td>
<td>@if($i->guest)<x-ui.user-name :user="$i->guest" />@else {{ $i->guest_name }}@endif<br><bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($i->mobile) }}</bdi><br>@if($level = $i->guest?->effectiveClubLevel())<x-ui.club-level :level="$level" />@endif</td>
<td>@if(!$i->launched_at && $allowed && $i->response==='pending')
<input type="hidden" name="methods_present[{{ $i->id }}]" value="1">
@foreach($methodDefinitions as $key=>$definition)<x-ui.checkbox error-bag="rsvpGuests" :id="'recipient-'.$i->id.'-'.$key" :name="'methods['.$i->id.'][]'" :value="$key" :label="__($definition['label'])" :checked="in_array($key,old('methods.'.$i->id,$methods))" />@endforeach
<details><summary>{{ __('cheft-rsvp::ui.destination') }}</summary><x-ui.select error-bag="rsvpGuests" :id="'address-'.$i->id" :name="'addresses['.$i->id.']'" :label="__('cheft-rsvp::ui.destination')"><option value="">{{ __('cheft-rsvp::ui.default') }}</option>@foreach(($i->guest?->postalAddresses ?? collect()) as $address)<option value="{{ $address->id }}" @selected((string)old('addresses.'.$i->id)===(string)$address->id)>{{ $address->title }} — {{ $address->address }}</option>@endforeach</x-ui.select></details>
@if(in_array('printed',$methods) && (!$i->guest || $i->guest->postalAddresses->isEmpty()))<p class="field-error">{{ __('cheft-rsvp::ui.address_required') }}</p>@endif
@else @foreach($methods as $method)<p>{{ __($methodDefinitions[$method]['label']??'cheft-rsvp::ui.'.$method) }}</p>@endforeach @endif
@if(in_array('digital',$methods) && !$i->guest?->email_verified_at)<p class="field-hint">{{ __('cheft-rsvp::ui.email_omitted') }}</p>@endif</td>
<td>{{ __('cheft-rsvp::ui.'.($i->launched_at?'launch_done':($i->response!=='pending'?'already_answered':($allowed?'launch_pending':'not_eligible')))) }}
@if($shipment)<br>{{ __('cheft-dispatch::ui.'.$shipment->status) }}@can('dispatch.view')<br><a class="link" href="{{ route('dispatch.show',$shipment) }}">{{ __('cheft-rsvp::ui.shipment') }} #{{ $shipment->id }}</a>@endcan @endif
@if($message=$i->messages->first())<br>{{ __('cheft-rsvp::ui.latest_message') }}: {{ $message->smsLog ? __('sms.statuses.'.$message->deliveryStatus()) : __('cheft-rsvp::ui.'.$message->status) }}@endif</td>
<td>
    <x-ui.row-actions>
        @if(app(\App\Services\Accounts\ActivityHistory::class)->canView(auth()->user()))
        <x-ui.row-action icon="eye" :href="route('rsvp.admin.invitation.history', [$event, $i])">
            {{ __('cheft-rsvp::ui.history') }}
        </x-ui.row-action>
        @endif
    </x-ui.row-actions>
</td></tr>
@empty<tr><td colspan="5">{{ __('cheft-rsvp::ui.empty') }}</td></tr>@endforelse
