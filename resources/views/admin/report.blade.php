@extends('cheft-rsvp::layouts.panel')

@section('title', $event->title.' — '.__('cheft-rsvp::ui.report'))

@section('rsvp-content')
    <x-ui.page :title="$event->title.' — '.__('cheft-rsvp::ui.report')">
        <x-slot:actions>
            <x-ui.button
                :href="request()->fullUrlWithQuery(['csv' => 1])"
                variant="secondary"
            >
                {{ __('cheft-rsvp::ui.export') }}
            </x-ui.button>
        </x-slot:actions>

        <div class="rsvp-grid">
            @foreach ($summary as $key => $value)
                <div class="rsvp-stat">
                    <span>{{ __('cheft-rsvp::ui.'.$key) }}</span>
                    <strong>{{ $value }}</strong>
                </div>
            @endforeach
        </div>

        <form
            class="rsvp-report-filters ui-form-toolbar ui-filter-bar"
            data-ui-ajax-filter data-ui-ajax-target="#rsvp-report-results"
            method="GET"
            action="{{ route('rsvp.admin.report', $event) }}"
        >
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
                            {{ __('cheft-rsvp::ui.'.$value) }}
                        </option>
                    @endforeach
                </x-ui.select>
            @endforeach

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
                        @foreach ($invitation->messages->take(3) as $message)
                            <div>
                                {{ __('cheft-rsvp::ui.'.$message->kind) }}:
                                {{ __('cheft-rsvp::ui.'.$message->status) }}
                            </div>
                        @endforeach
                    </td>

                    <td>
                        <x-ui.row-actions>
                            @can('rsvp.invite')
                                <form
                                    method="POST"
                                    action="{{ route('rsvp.admin.resend', $invitation) }}"
                                >
                                    @csrf

                                    <x-ui.row-action type="submit" icon="send">
                                        {{ __('cheft-rsvp::ui.resend') }}
                                    </x-ui.row-action>
                                </form>
                            @endcan
                        </x-ui.row-actions>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="7">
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
@endsection
