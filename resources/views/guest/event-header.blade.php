@php
    $siteName = \App\Models\Setting::valueFor('general', 'site_name', config('app.name', 'Cheft'));
    $image = app(\App\Services\BrandingAssetManager::class)->displayImage('login', $siteName);
@endphp
<header class="rsvp-event-header">
    <div class="rsvp-event-identity">
        @if($image)<div class="rsvp-event-logo"><x-ui.brand-image :image="$image" /></div>@endif
        <div class="rsvp-event-text"><h1 title="{{ $invitation->event->title }}">{{ $invitation->event->title }}</h1><p title="{{ $invitation->event->venue }}">{{ $invitation->event->venue }}</p></div>
    </div>
    <div class="rsvp-event-tools">
        <x-locale-switcher id="rsvp-locale" variant="panel" />
        @can('profile.access')<x-ui.button :href="route('panel.profile')" variant="secondary" class="rsvp-account-button" :aria-label="__('cheft-rsvp::ui.back_to_account')"><x-ui.icon name="user" /><span class="rsvp-account-label">{{ __('cheft-rsvp::ui.back_to_account') }}</span></x-ui.button>@endcan
    </div>
</header>
