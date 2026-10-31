@extends('cheft-rsvp::layouts.panel')

@section('title', __('cheft-rsvp::ui.event_details'))

@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.event_details')">
        @include('cheft-rsvp::admin.event-fields-form', ['formId' => 'event', 'useOld' => true])
    </x-ui.page>
@endsection