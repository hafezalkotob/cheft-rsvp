@include('cheft-rsvp::partials.styles')

<x-ui.dashboard-card
    id="dashboard-rsvp"
    class="rsvp"
    :title="__('cheft-rsvp::ui.my_invitations')"
    :action-href="route('rsvp.mine')"
    :action-label="__('cheft-rsvp::ui.all_my_invitations')"
>
    @include('cheft-rsvp::guest.invitation-cards', ['invitations' => $invitations, 'headingLevel' => 3])
</x-ui.dashboard-card>
