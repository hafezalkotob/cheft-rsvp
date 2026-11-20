@extends('cheft-rsvp::layouts.panel')

@section('rsvp-content')
    @php
        $dates = app(\App\Support\DatePresenter::class);
        $providers = app(\App\Sms\SmsRegistry::class)->providers();
        $providerLabel = fn ($id) => __($providers[$id]['label'] ?? $id ?? '—');
        $messageStatus = fn ($message) => $message->smsLog
            ? __('sms.statuses.'.$message->deliveryStatus())
            : __('cheft-rsvp::ui.'.$message->status);
    @endphp

    <x-ui.page :title="__('cheft-rsvp::ui.history')" :description="$event->title.' — '.$invitation->guest_name">
        <x-slot:actions>
            @can('rsvp.invite')
                <x-ui.button variant="secondary" :href="route('rsvp.admin.event.guests', $event)">{{ __('cheft-rsvp::ui.guest_list') }}</x-ui.button>
            @endcan
        </x-slot:actions>
        <x-ui.edit-errors />
        <p class="field-hint">{{ __('cheft-rsvp::ui.history_hint') }}</p>

        @include('cheft-rsvp::admin.timeline')
        @if ($shipment)
            <h2 class="ui-detail-heading">{{ __('cheft-rsvp::ui.printed') }}</h2>
            <x-ui.detail-list>
                <x-ui.detail-item :label="__('cheft-rsvp::ui.destination')">{{ $shipment->address_snapshot['address'] ?? '—' }}</x-ui.detail-item>
                <x-ui.detail-item :label="__('cheft-dispatch::ui.zone')">{{ $shipment->zone?->title ?? '—' }}</x-ui.detail-item>
                <x-ui.detail-item :label="__('cheft-dispatch::ui.courier')">{{ $shipment->courier?->displayName() ?? '—' }}</x-ui.detail-item>
                <x-ui.detail-item :label="__('cheft-rsvp::ui.dispatch_status')">{{ __('cheft-dispatch::ui.'.$shipment->status) }}</x-ui.detail-item>
                <x-ui.detail-item :label="__('cheft-dispatch::ui.delivered_at')">{{ $dates->dateTime($shipment->delivered_at) ?: '—' }}</x-ui.detail-item>
            </x-ui.detail-list>
            @can('dispatch.view')
                <a class="link" href="{{ route('dispatch.show', $shipment) }}">{{ __('cheft-rsvp::ui.manage_dispatch') }}</a>
            @endcan
        @endif

        <x-ui.table :caption="__('cheft-rsvp::ui.history')">
            <x-slot:head>
                <tr>
                    <th scope="col">{{ __('sms.date') }}</th>
                    <th scope="col">{{ __('sms.channel') }}</th>
                    <th scope="col">{{ __('sms.provider') }}</th>
                    <th scope="col">{{ __('sms.status') }}</th>
                    <th scope="col">{{ __('cheft-rsvp::ui.actions') }}</th>
                </tr>
            </x-slot:head>

            @forelse ($messages as $m)
                <tr>
                    <td><bdi>{{ $dates->dateTime($m->created_at) }}</bdi></td>
                    <td>
                        {{ __('cheft-rsvp::ui.sms_'.$m->kind) }}<br>
                        <small>{{ __('cheft-rsvp::ui.channel_'.$m->channel) }}</small>
                    </td>
                    <td>{{ $providerLabel($m->smsLog?->provider) }}</td>
                    <td>
                        <x-ui.badge :variant="match ($m->deliveryStatus()) {
                            'delivered' => 'success',
                            'failed', 'undelivered' => 'danger',
                            'uncertain', 'unknown' => 'warning',
                            default => 'secondary',
                        }">{{ $messageStatus($m) }}</x-ui.badge>
                    </td>
                    <td>
                        <x-ui.row-actions>
                            <x-ui.row-action icon="eye" data-ui-dialog-open="rsvp-message-{{ $m->id }}"
                                aria-haspopup="dialog" aria-controls="rsvp-message-{{ $m->id }}">
                                {{ __('sms.view') }}
                            </x-ui.row-action>
                        </x-ui.row-actions>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">{{ __('cheft-rsvp::ui.no_message') }}</td></tr>
            @endforelse
        </x-ui.table>

        @foreach ($messages as $m)
            @php
                $details = [
                    'sms.channel' => __('cheft-rsvp::ui.channel_'.$m->channel),
                    'sms.status' => $messageStatus($m),
                    'sms.provider' => $providerLabel($m->smsLog?->provider),
                    'sms.date' => $dates->dateTime($m->created_at),
                    'sms.reference' => $m->smsLog?->reference,
                    'cheft-rsvp::ui.sent_by' => $m->actor?->displayName() ?? ($m->actor_id ? '#'.$m->actor_id : __('cheft-rsvp::ui.system_actor')),
                    'cheft-rsvp::ui.destination' => $m->channel === 'email' ? $m->destination : \App\Support\MobileNumber::display($m->smsLog?->mobile ?? $invitation->mobile),
                    'cheft-rsvp::ui.due_at' => $dates->dateTime($m->available_at),
                    'cheft-rsvp::ui.sent_at' => $dates->dateTime($m->sent_at),
                ];
                if ($m->resend_of) {
                    $details['cheft-rsvp::ui.resend_of'] = '#'.$m->resend_of;
                }
                if ($m->error) {
                    $key = 'cheft-rsvp::ui.error_'.$m->error;
                    $details['cheft-rsvp::ui.send_error'] = \Illuminate\Support\Facades\Lang::has($key) ? __($key) : $m->error;
                }
            @endphp

            <x-ui.dialog :id="'rsvp-message-'.$m->id" :title="__('cheft-rsvp::ui.sms_'.$m->kind)">
                <section class="ui-dialog-section">
                    <h3>{{ __('sms.details') }}</h3>
                    <x-ui.detail-list>
                        @foreach ($details as $label => $value)
                            <x-ui.detail-item :label="__($label)"><bdi>{{ $value ?: '—' }}</bdi></x-ui.detail-item>
                        @endforeach
                    </x-ui.detail-list>
                    @if ($m->channel === 'email')
                        <p class="field-hint">{{ __('cheft-rsvp::ui.email_delivery_hint') }}</p>
                    @endif
                </section>

                @foreach (($m->smsLog?->deliveries ?? []) as $attempt)
                    @php
                        $attemptDetails = [
                            'date' => $dates->dateTime($attempt->created_at),
                            'provider' => $providerLabel($attempt->provider),
                            'status' => __('sms.statuses.'.$attempt->status),
                            'request_id' => $attempt->request_id,
                            'message_id' => $attempt->message_id,
                            'pattern' => $attempt->pattern,
                            'raw_status' => $attempt->provider_status,
                            'http_status' => $attempt->http_status,
                            'error' => $attempt->error_code ? __('sms.errors.'.$attempt->error_code) : null,
                            'cost' => $attempt->cost,
                            'pages' => $attempt->pages,
                            'accepted_at' => $dates->dateTime($attempt->accepted_at),
                            'delivered_at' => $dates->dateTime($attempt->delivered_at),
                            'provider_updated_at' => $dates->dateTime($attempt->provider_updated_at),
                            'checked_at' => $dates->dateTime($attempt->checked_at),
                        ];
                    @endphp
                    <section class="ui-dialog-section">
                        <h3>{{ __('sms.attempt_number', ['number' => $loop->remaining + 1]) }}</h3>
                        <x-ui.detail-list>
                            @foreach ($attemptDetails as $field => $value)
                                <x-ui.detail-item :label="__('sms.'.$field)"><bdi>{{ filled($value) ? $value : '—' }}</bdi></x-ui.detail-item>
                            @endforeach
                        </x-ui.detail-list>
                    </section>
                @endforeach

                <div class="ui-form-actions">
                    @if ($canManageInvitations && $m->smsLog)
                        <form method="POST" action="{{ route('rsvp.admin.invitation.sync', [$event, $invitation, $m]) }}">
                            @csrf
                            <x-ui.button type="submit" variant="secondary">{{ __('cheft-rsvp::ui.refresh_delivery') }}</x-ui.button>
                        </form>
                    @endif
                    @if ($canManageInvitations && ($m->id === ($retryableConfirmationId ?? null) || ($invitation->response === 'pending'
                        && ! in_array($m->status, ['queued', 'sending'], true)
                        && in_array($m->kind, ['invitation', 'notice_invitation', 'digital_invitation', 'printed_delivery'], true))))
                        <form method="POST" action="{{ route('rsvp.admin.invitation.message.resend', [$event, $invitation, $m]) }}" class="ui-form-stack">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <x-ui.checkbox :id="'resend-'.$m->id" name="confirmed" :label="__('cheft-rsvp::ui.resend_warning')" required />
                            <x-ui.button type="submit" variant="secondary">
                                {{ __($m->kind === 'confirmation' ? 'cheft-rsvp::ui.resend_confirmation' : 'cheft-rsvp::ui.resend_channel') }}
                            </x-ui.button>
                        </form>
                    @endif
                </div>
            </x-ui.dialog>
        @endforeach

        <x-ui.pagination :paginator="$messages" />
    </x-ui.page>
@endsection
