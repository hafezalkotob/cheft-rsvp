@extends('panel.layouts.panel')

@section('title', __('cheft-rsvp::ui.title'))

@push('styles')
    <link
        rel="stylesheet"
        href="{{ asset('vendor/cheft-rsvp/rsvp.css') }}"
    >
@endpush

@section('content')
    <div class="rsvp">
        @include('cheft-rsvp::partials.alerts')

        @yield('rsvp-content')
    </div>
@endsection