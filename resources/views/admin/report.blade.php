@extends('cheft-rsvp::layouts.panel')

@section('title', __('cheft-rsvp::ui.manage_guests'))

@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.manage_guests')" :description="$event->title">
        <x-slot:navigation>@include('cheft-rsvp::admin.invitation-navigation', ['directoryView' => 'attendance'])</x-slot:navigation>
        <x-slot:actions>
            @if(auth()->user()->can('rsvp.invite') && auth()->user()->can('users.view'))
                <x-ui.button variant="secondary" data-ui-dialog-open="rsvp-followup">{{ __('cheft-rsvp::ui.followup') }}</x-ui.button>
            @endif
            <x-ui.button
                :href="request()->fullUrlWithQuery(['csv' => 1])"
                variant="secondary"
            >
                {{ __('cheft-rsvp::ui.export') }}
            </x-ui.button>
        </x-slot:actions>

        @include('cheft-rsvp::admin.workspace-summary')

        <form
            class="rsvp-report-filters ui-form-toolbar ui-filter-bar"
            data-ui-ajax-filter data-ui-ajax-target="#rsvp-report-results"
            method="GET"
            action="{{ route('rsvp.admin.event.guests', $event) }}"
        >
            <input type="hidden" name="view" value="attendance">
            <x-ui.input
                id="rsvp-report-search"
                name="q"
                type="search"
                :label="__('cheft-rsvp::ui.search')"
                :value="request('q')"
                :old-input="false"
                maxlength="100"
            />

            @foreach ([
                'response' => ['pending', 'confirmed', 'declined', 'cancelled'],
                'attendance' => ['present', 'absent', 'early', 'on_time', 'late', 'unreserved'],
                'rsvp_completion' => ['with_rsvp', 'without_rsvp', 'unrecorded'],
                'verification_method' => ['sms_otp', 'staff_code', 'unrecorded'],
            ] as $field => $values)
                <x-ui.select
                    :id="'rsvp-report-'.$field"
                    :name="$field"
                    :label="__('cheft-rsvp::ui.'.$field)"
                >
                    <option value="">
                        {{ __('cheft-rsvp::ui.all') }}
                    </option>

                    @foreach ($values as $value)
                        <option
                            value="{{ $value }}"
                            @selected(request($field) === $value)
                        >
                            {{ __('cheft-rsvp::ui.'.($field === 'verification_method' ? 'verification_' : '').$value) }}
                        </option>
                    @endforeach
                </x-ui.select>
            @endforeach

            <x-ui.select name="slot_id" :label="__('cheft-rsvp::ui.slot')">
                <option value="">{{ __('cheft-rsvp::ui.all') }}</option>
                @foreach($event->slots as $slot)<option value="{{ $slot->id }}" @selected((string)request('slot_id') === (string)$slot->id)>{{ $slot->label() }}</option>@endforeach
            </x-ui.select>
            <x-ui.filter-submit />
        </form>

        <div id="rsvp-report-results" class="ui-filter-results">
        <x-ui.table :caption="__('cheft-rsvp::ui.report')">
            <x-slot:head>
                <tr>
                    @foreach ([
                        'guest',
                        'response',
                        'slot',
                        'companions',
                        'attendance',
                        'rsvp_completion',
                        'verification_method',
                        'sms',
                        'actions',
                    ] as $field)
                        <th scope="col">
                            {{ __('cheft-rsvp::ui.'.$field) }}
                        </th>
                    @endforeach
                </tr>
            </x-slot:head>

            @forelse ($invitations as $invitation)
                <tr>
                    <td>
                        {{ $invitation->guest_name }}
                        <br>
                        <bdi dir="ltr">{{ \App\Support\MobileNumber::display($invitation->mobile) }}</bdi>
                        <br>
                        <bdi dir="ltr">{{ $invitation->code }}</bdi>
                    </td>

                    <td>
                        {{ __('cheft-rsvp::ui.'.$invitation->response) }}
                    </td>

                    <td>{{ $invitation->slot?->label() ?? '—' }}</td>

                    <td>
                        {{ $invitation->companions }} /
                        {{ $invitation->checkin?->companions ?? '—' }}
                    </td>

                    <td>
                        {{ __('cheft-rsvp::ui.'.$invitation->attendance()) }}
                        <br>
                        <bdi dir="ltr">
                            {{ app(\App\Support\DatePresenter::class)->dateTime(
                                $invitation->checkin?->arrived_at
                            ) }}
                        </bdi>

                        @if ($invitation->checkin?->exception)
                            <br>
                            {{ __('cheft-rsvp::ui.exception') }}:
                            {{ $invitation->checkin->reason }}
                        @endif
                    </td>

                    <td>
                        @if ($invitation->checkin)
                            <x-ui.badge :variant="$invitation->checkin->without_rsvp ? 'warning' : 'info'">
                                {{ __('cheft-rsvp::ui.'.($invitation->checkin->without_rsvp === null ? 'unrecorded' : ($invitation->checkin->without_rsvp ? 'without_rsvp' : 'with_rsvp'))) }}
                            </x-ui.badge>
                        @else
                            —
                        @endif
                    </td>

                    <td>
                        @if ($invitation->checkin)
                            {{ __('cheft-rsvp::ui.verification_'.($invitation->checkin->verification_method ?? 'unrecorded')) }}
                            <br>
                            {{ __('cheft-rsvp::ui.reception_operator') }}: {{ $invitation->checkin->operator?->displayName() ?? '—' }}
                            <br>
                            <bdi dir="ltr">{{ app(\App\Support\DatePresenter::class)->dateTime($invitation->checkin->verified_at) }}</bdi>
                        @else
                            —
                        @endif
                    </td>

                    <td>
                        @foreach ($invitation->messages->take(3) as $message)
                            <div>
                                {{ __('cheft-rsvp::ui.'.$message->kind) }}:
                                {{ $message->smsLog ? __('sms.statuses.'.$message->deliveryStatus()) : __('cheft-rsvp::ui.'.$message->status) }}
                            </div>
                        @endforeach
                    </td>

                    <td>
                        <x-ui.row-actions>
                            @if(app(\App\Services\Accounts\ActivityHistory::class)->canView(auth()->user()))
                            <x-ui.row-action icon="eye" :href="route('rsvp.admin.invitation.history', [$event, $invitation])">{{ __('cheft-rsvp::ui.history') }}</x-ui.row-action>
                            @endif

                        </x-ui.row-actions>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="9">
                        {{ __('cheft-rsvp::ui.empty') }}
                    </td>
                </tr>
            @endforelse
        </x-ui.table>

        <p class="field-hint rsvp-report-hint">
            {{ __('cheft-rsvp::ui.report_hint') }}
        </p>

        <x-ui.pagination :paginator="$invitations" />
        </div>
    </x-ui.page>
    @include('cheft-rsvp::admin.followup-dialog')
@endsection
