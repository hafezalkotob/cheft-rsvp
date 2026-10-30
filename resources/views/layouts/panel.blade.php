@extends('panel.layouts.panel')

@section('title', __('cheft-rsvp::ui.title'))

@once('cheft-rsvp-styles')
@push('styles')
    <link
        rel="stylesheet"
        href="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/rsvp.css') }}"
    >
@endpush
@endonce

@section('content')
    <div class="rsvp">
        @include('cheft-rsvp::partials.alerts')

        @yield('rsvp-content')
    </div>
@endsection