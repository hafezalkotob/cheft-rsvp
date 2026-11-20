@php($visitView = request()->routeIs('rsvp.admin.visits'))
@php($teamView = request()->routeIs('rsvp.admin.operators.*'))
@php($receptionView = request()->routeIs('rsvp.reception.*'))
@php($attendanceView = ($directoryView ?? null) === 'attendance' || request()->routeIs('rsvp.admin.report') || request('view') === 'attendance')
<x-ui.status-tabs :label="__('cheft-rsvp::ui.manage_guests')">
    @if(auth()->user()->can('rsvp.invite') && auth()->user()->can('users.view'))
        <a class="ui-page-tab" href="{{ route('rsvp.admin.event.guests', $event) }}" aria-current="{{ !$visitView && !$teamView && !$receptionView && !request()->routeIs('rsvp.admin.invitation.plan') && !$attendanceView ? 'page' : 'false' }}">{{ __('cheft-rsvp::ui.view_invitations') }}</a>
    @endif
    @can('rsvp.report')
        <a class="ui-page-tab" href="{{ route('rsvp.admin.visits', $event) }}" aria-current="{{ $visitView ? 'page' : 'false' }}">{{ __('cheft-rsvp::ui.visit_history') }}</a>
        <a class="ui-page-tab" href="{{ route('rsvp.admin.event.guests', ['event' => $event, 'view' => 'attendance']) }}" aria-current="{{ $attendanceView ? 'page' : 'false' }}">{{ __('cheft-rsvp::ui.view_attendance') }}</a>
    @endcan
    @if($event->status === 'published' && app(\Hafezalkotob\CheftRsvp\Services\OperatorAccess::class)->allows($event, auth()->user()))
        <a class="ui-page-tab" href="{{ route('rsvp.reception.index', $event) }}" aria-current="{{ $receptionView ? 'page' : 'false' }}">{{ __('cheft-rsvp::ui.reception') }}</a>
    @endif
    @can('rsvp.manage')
        <a class="ui-page-tab" href="{{ route('rsvp.admin.operators.index', $event) }}" aria-current="{{ $teamView ? 'page' : 'false' }}">{{ __('cheft-rsvp::ui.reception_people') }}</a>
        <a class="ui-page-tab" href="{{ route('rsvp.admin.invitation.plan', $event) }}" aria-current="{{ request()->routeIs('rsvp.admin.invitation.plan') ? 'page' : 'false' }}">{{ __('cheft-rsvp::ui.invitation_settings') }}</a>
    @endcan
</x-ui.status-tabs>
