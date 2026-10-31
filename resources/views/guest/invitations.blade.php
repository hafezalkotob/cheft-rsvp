@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.my_invitations'))
@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.my_invitations')">
        @include('cheft-rsvp::guest.mine')
    </x-ui.page>
@endsection
