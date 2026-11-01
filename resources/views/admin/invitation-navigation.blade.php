@can('rsvp.invite')<x-ui.button variant="secondary" :href="route('rsvp.admin.event.guests',$event)">{{ __('cheft-rsvp::ui.manage_guests') }}</x-ui.button>@endcan
@can('rsvp.manage')<x-ui.button variant="secondary" :href="route('rsvp.admin.invitation.plan',$event)">{{ __('cheft-rsvp::ui.invitation_plan') }}</x-ui.button>@endcan
@can('rsvp.invite')<x-ui.button variant="secondary" :href="route('rsvp.admin.invitation.preview',$event)">{{ __('cheft-rsvp::ui.dispatch_preview') }}</x-ui.button>@endcan
