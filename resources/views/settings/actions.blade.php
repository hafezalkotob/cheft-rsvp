@can('rsvp.manage')
        <x-ui.button
            :href="route('rsvp.admin.index')"
            variant="secondary"
        >
            {{ __('cheft-rsvp::ui.events') }}
        </x-ui.button>
    @endcan
