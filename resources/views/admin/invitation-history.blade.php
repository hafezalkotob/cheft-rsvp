@extends('cheft-rsvp::layouts.panel')
@section('rsvp-content')
<x-ui.page :title="__('cheft-rsvp::ui.history')" :description="$event->title.' — '.$invitation->guest_name">
<x-slot:navigation>@include('cheft-rsvp::admin.invitation-navigation')</x-slot:navigation>
<x-ui.edit-errors />
<p class="field-hint">{{ __('cheft-rsvp::ui.history_hint') }}</p>
@if($shipment)
<h2>{{ __('cheft-rsvp::ui.printed') }}</h2>
<dl class="rsvp-facts"><dt>{{ __('cheft-rsvp::ui.destination') }}</dt><dd>{{ $shipment->address_snapshot['address']??'' }}</dd><dt>{{ __('cheft-dispatch::ui.zone') }}</dt><dd>{{ $shipment->zone?->title }}</dd><dt>{{ __('cheft-dispatch::ui.courier') }}</dt><dd>{{ $shipment->courier?->displayName() }}</dd><dt>{{ __('cheft-rsvp::ui.dispatch_status') }}</dt><dd>{{ __('cheft-dispatch::ui.'.$shipment->status) }}</dd><dt>{{ __('cheft-dispatch::ui.delivered_at') }}</dt><dd>{{ app(\App\Support\DatePresenter::class)->dateTime($shipment->delivered_at) }}</dd></dl>
@can('dispatch.view')<a class="link" href="{{ route('dispatch.show',$shipment) }}">{{ __('cheft-rsvp::ui.manage_dispatch') }}</a>@endcan
@endif
@forelse($messages as $m)
<details class="rsvp-box" @if($loop->first) open @endif><summary>{{ __('cheft-rsvp::ui.channel_'.$m->channel) }} — {{ __('cheft-rsvp::ui.sms_'.$m->kind) }} — {{ $m->smsLog ? __('sms.statuses.'.$m->deliveryStatus()) : __('cheft-rsvp::ui.'.$m->status) }} — {{ app(\App\Support\DatePresenter::class)->dateTime($m->created_at) }}</summary>
<dl class="rsvp-facts">
<dt>{{ __('cheft-rsvp::ui.sent_by') }}</dt><dd>{{ $m->actor?->displayName() ?? ($m->actor_id ? '#'.$m->actor_id : __('cheft-rsvp::ui.system_actor')) }}</dd>
<dt>{{ __('cheft-rsvp::ui.destination') }}</dt><dd><bdi dir="ltr">{{ $m->channel==='email' ? $m->destination : \App\Support\MobileNumber::display($invitation->mobile) }}</bdi></dd>
<dt>{{ __('cheft-rsvp::ui.due_at') }}</dt><dd>{{ app(\App\Support\DatePresenter::class)->dateTime($m->available_at) }}</dd>
<dt>{{ __('cheft-rsvp::ui.sent_at') }}</dt><dd>{{ app(\App\Support\DatePresenter::class)->dateTime($m->sent_at) }}</dd>
@if($m->resend_of)<dt>{{ __('cheft-rsvp::ui.resend_of') }}</dt><dd>#{{ $m->resend_of }}</dd>@endif
@if($m->error)<dt>{{ __('cheft-rsvp::ui.send_error') }}</dt><dd>{{ \Illuminate\Support\Facades\Lang::has('cheft-rsvp::ui.error_'.$m->error) ? __('cheft-rsvp::ui.error_'.$m->error) : $m->error }}</dd>@endif
</dl>
@if($m->channel==='email')<p class="field-hint">{{ __('cheft-rsvp::ui.email_delivery_hint') }}</p>@endif
@foreach(($m->smsLog?->deliveries ?? collect()) as $attempt)
<p>{{ __('sms.statuses.'.$attempt->status) }} · {{ $attempt->provider }} · <bdi dir="ltr">{{ $attempt->message_id ?? $attempt->request_id }}</bdi> · {{ app(\App\Support\DatePresenter::class)->dateTime($attempt->delivered_at) }}</p>
@endforeach
<div class="ui-form-actions">
@if($m->smsLog)
<form method="POST" action="{{ route('rsvp.admin.invitation.sync',[$event,$invitation,$m]) }}">@csrf<x-ui.button type="submit" variant="secondary">{{ __('cheft-rsvp::ui.refresh_delivery') }}</x-ui.button></form>
@endif
@if($invitation->response==='pending' && !in_array($m->status,['queued','sending']) && in_array($m->kind,['invitation','notice_invitation','digital_invitation','printed_delivery']))
<form method="POST" action="{{ route('rsvp.admin.invitation.message.resend',[$event,$invitation,$m]) }}" class="ui-form-stack">@csrf
<input type="hidden" name="request_key" value="{{ (string)\Illuminate\Support\Str::uuid() }}">
<x-ui.checkbox :id="'resend-'.$m->id" name="confirmed" :label="__('cheft-rsvp::ui.resend_warning')" required />
<x-ui.button type="submit" variant="secondary">{{ __('cheft-rsvp::ui.resend_channel') }}</x-ui.button></form>
@endif
</div></details>
@empty<p>{{ __('cheft-rsvp::ui.no_message') }}</p>@endforelse
<x-ui.pagination :paginator="$messages" />
</x-ui.page>
@endsection
