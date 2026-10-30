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

<body class="rsvp-guest-page">
    <main class="rsvp rsvp-guest">
        <div class="rsvp-top">
            <span class="rsvp-brand">RSVP</span>

            <x-locale-switcher
                id="rsvp-locale"
                variant="panel"
            />
            @can('profile.access')
                <x-ui.button
                    :href="route('panel.profile')"
                    variant="secondary"
                >
                    {{ __('cheft-rsvp::ui.back_to_account') }}
                </x-ui.button>
            @endcan
        </div>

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