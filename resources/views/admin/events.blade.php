@extends('cheft-rsvp::layouts.panel')

@section('title', __('cheft-rsvp::ui.events'))

@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.events')">
        <x-slot:actions>
            @can('rsvp.manage')
                <x-ui.button data-ui-dialog-open="rsvp-event-new">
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
                            @can('rsvp.invite')
                                @can('users.view')
                                    <x-ui.row-action icon="user" :href="route('rsvp.admin.event.users', $event)">{{ __('cheft-rsvp::ui.manage_users') }}</x-ui.row-action>
                                @endcan
                            @endcan
                            @can('rsvp.manage')
                                <x-ui.row-action icon="settings"
                                    href="{{ route('rsvp.admin.show', $event) }}"
                                >
                                    {{ __('cheft-rsvp::ui.manage_slots') }}
                                </x-ui.row-action>
                            @endcan

                            @can('rsvp.manage')
                                <x-ui.row-action icon="edit" data-ui-dialog-open="rsvp-event-edit-{{ $event->id }}">{{ __('cheft-rsvp::ui.edit') }}</x-ui.row-action>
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
    @can('rsvp.manage')
        <div @if(is_string(old('_event_form'))) data-rsvp-event-reopen="{{ old('_event_form') }}" @endif>
            @foreach($events as $event)
                @php
                    $dialogKey = 'edit-'.$event->id;
                @endphp
                <x-ui.dialog :id="'rsvp-event-'.$dialogKey" :title="__('cheft-rsvp::ui.edit')">
                    @include('cheft-rsvp::admin.event-fields-form', ['formId' => 'rsvp-event-'.$dialogKey, 'useOld' => old('_event_form') === $dialogKey])
                </x-ui.dialog>
            @endforeach
            @php
                $dialogKey = 'new';
                $event = new \Hafezalkotob\CheftRsvp\Models\Event(['status' => 'draft', 'max_companions' => 0, 'early_minutes' => 30, 'late_minutes' => 15]);
            @endphp
            <x-ui.dialog id="rsvp-event-new" :title="__('cheft-rsvp::ui.create_event')">
                @include('cheft-rsvp::admin.event-fields-form', ['formId' => 'rsvp-event-new', 'useOld' => old('_event_form') === 'new'])
            </x-ui.dialog>
        </div>
        @push('scripts')<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/slots.js') }}" defer></script>@endpush
    @endcan
@endsection