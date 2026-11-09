@php($onGuestPage = request()->routeIs('rsvp.admin.event.guests'))

@can('rsvp.invite')
    @unless ($onGuestPage)
        <x-ui.button variant="secondary" :href="route('rsvp.admin.event.guests', $event)">
            {{ __('cheft-rsvp::ui.manage_guests') }}
        </x-ui.button>
    @endunless
@endcan

@can('rsvp.manage')
    @unless (request()->routeIs('rsvp.admin.invitation.plan'))
        @if ($onGuestPage)
            <x-ui.status-tabs :label="__('cheft-rsvp::ui.manage_guests')">
                <a class="ui-page-tab" href="{{ route('rsvp.admin.invitation.plan', $event) }}">
                    {{ __('cheft-rsvp::ui.invitation_settings') }}
                </a>
            </x-ui.status-tabs>
        @else
            <x-ui.button variant="secondary" :href="route('rsvp.admin.invitation.plan', $event)">
                {{ __('cheft-rsvp::ui.invitation_plan') }}
            </x-ui.button>
        @endif
    @endunless
@endcan
