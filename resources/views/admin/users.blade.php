@extends('cheft-rsvp::layouts.panel')

@section('title', __('cheft-rsvp::ui.invite'))

@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.invite')">
        <form
            method="GET"
            action="{{ route('rsvp.admin.users') }}"
            class="rsvp-users-filters"
        >
            @if (request()->filled('event_id'))
                <input
                    type="hidden"
                    name="event_id"
                    value="{{ request('event_id') }}"
                >
            @endif

            <x-ui.input
                id="rsvp-users-search"
                name="q"
                type="search"
                :label="__('cheft-rsvp::ui.search')"
                :value="request('q')"
                :old-input="false"
                maxlength="100"
            />

            <x-ui.select
                id="rsvp-users-role"
                name="role"
                :label="__('cheft-rsvp::ui.role')"
            >
                <option value="">
                    {{ __('cheft-rsvp::ui.all') }}
                </option>

                @foreach ($roles as $role)
                    <option
                        value="{{ $role->id }}"
                        @selected(
                            is_scalar(request('role'))
                            && (string) request('role') === (string) $role->id
                        )
                    >
                        {{ $role->translatedTitle() }}
                    </option>
                @endforeach
            </x-ui.select>

            <x-ui.button type="submit" variant="secondary">
                {{ __('cheft-rsvp::ui.filter') }}
            </x-ui.button>
        </form>

        @include('cheft-rsvp::hooks.bulk')

        <x-ui.table :caption="__('cheft-rsvp::ui.invite')">
            <x-slot:head>
                <tr>
                    @include('cheft-rsvp::hooks.select-header')

                    <th scope="col">
                        {{ __('cheft-rsvp::ui.name') }}
                    </th>

                    <th scope="col">
                        {{ __('cheft-rsvp::ui.mobile') }}
                    </th>
                </tr>
            </x-slot:head>

            @forelse ($users as $user)
                <tr>
                    @include('cheft-rsvp::hooks.select-cell')

                    <td>
                        {{ $user->name
                            ?: trim($user->first_name.' '.$user->last_name)
                            ?: __('users.no_name') }}
                    </td>

                    <td>
                        <bdi dir="ltr">{{ $user->mobile }}</bdi>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="3">
                        {{ __('cheft-rsvp::ui.empty') }}
                    </td>
                </tr>
            @endforelse
        </x-ui.table>

        <x-ui.pagination :paginator="$users" />
    </x-ui.page>
@endsection