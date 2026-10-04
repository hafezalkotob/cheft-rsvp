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

    <x-ui-assets area="account" />

    <link
        rel="stylesheet"
        href="{{ asset('vendor/cheft-rsvp/rsvp.css') }}"
    >

    @stack('styles')
</head>

<body class="rsvp-guest-page">
    <main class="rsvp rsvp-guest">
        <div class="rsvp-top">
            <span class="rsvp-brand">RSVP</span>

            <x-locale-switcher
                id="rsvp-locale"
                variant="panel"
            />
            @auth
                <x-ui.button
                    :href="url('/my-account')"
                    variant="secondary"
                >
                    {{ __('cheft-rsvp::ui.back_to_account') }}
                </x-ui.button>
            @endauth
        </div>

        @include('cheft-rsvp::partials.alerts')

        @yield('rsvp-content')
    </main>

    <script
        src="{{ asset('vendor/cheft-rsvp/guest.js') }}"
        defer
    ></script>

    @stack('scripts')
</body>
</html>