@php
    $locale = app()->getLocale();
    $direction = config("locales.supported.{$locale}.direction", 'rtl');
@endphp

<!doctype html>
<html lang="{{ str_replace('_', '-', $locale) }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">

    <title>@yield('title', __('cheft-rsvp::ui.title'))</title>

    <x-ui-assets area="public" />

    <link
        rel="stylesheet"
        href="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/rsvp.css') }}"
    >

    @stack('styles')
</head>

<body class="rsvp-guest-page @yield('guest-page-class')">
    <main class="rsvp rsvp-guest">
        @include('cheft-rsvp::guest.event-header')

        @include('cheft-rsvp::partials.alerts')

        @yield('rsvp-content')
    </main>

    <script
        src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/guest.js') }}"
        defer
    ></script>

    @stack('scripts')
</body>
</html>