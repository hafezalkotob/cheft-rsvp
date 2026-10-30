@extends('cheft-rsvp::layouts.panel')

@section('title', __('cheft-rsvp::ui.events'))

@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.events')">
        <x-slot:actions>
            @can('rsvp.manage')
                <x-ui.button :href="route('rsvp.admin.create')">
                    {{ __('cheft-rsvp::ui.create_event') }}
                </x-ui.button>
            @endcan
        </x-slot:actions>

        <x-ui.table :caption="__('cheft-rsvp::ui.events')">
            <x-slot:head>
                <tr>
                    <th scope="col">
                        {{ __('cheft-rsvp::ui.event_title') }}
                    </th>
                    <th scope="col">
                        {{ __('cheft-rsvp::ui.venue') }}
                    </th>
                    <th scope="col">
                        {{ __('cheft-rsvp::ui.status') }}
                    </th>
                    <th scope="col">
                        {{ __('cheft-rsvp::ui.invited') }}
                    </th>
                    <th scope="col">
                        {{ __('users.actions') }}
                    </th>
                </tr>
            </x-slot:head>

            @forelse ($events as $event)
                <tr>
                    <td>
                        <strong>{{ $event->title }}</strong>
                    </td>

                    <td>{{ $event->venue }}</td>

                    <td>
                        <span class="rsvp-badge">
                            {{ __('cheft-rsvp::ui.'.$event->status) }}
                        </span>
                    </td>

                    <td>{{ $event->invitations_count }}</td>

                    <td>
                        <x-ui.row-actions>
                            @can('rsvp.manage')
                                <x-ui.row-action icon="settings"
                                    href="{{ route('rsvp.admin.show', $event) }}"
                                >
                                    {{ __('cheft-rsvp::ui.manage') }}
                                </x-ui.row-action>
                            @endcan

                            @can('rsvp.report')
                                <x-ui.row-action icon="chart" :aria-label="__('cheft-rsvp::ui.report')"
                                    href="{{ route('rsvp.admin.report', $event) }}"
                                >
                                    {{ __('ui.actions.report') }}
                                </x-ui.row-action>
                            @endcan
                        </x-ui.row-actions>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="5">
                        {{ __('cheft-rsvp::ui.empty') }}
                    </td>
                </tr>
            @endforelse
        </x-ui.table>

        <x-ui.pagination :paginator="$events" />
    </x-ui.page>
@endsection