@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.my_invitations'))
@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.my_invitations')">
        @php($invitations = $sectionData['invitations'])
        @include('cheft-rsvp::guest.invitation-cards', ['invitations' => $invitations])
        <x-ui.pagination :paginator="$invitations" />
    </x-ui.page>
@endsection
