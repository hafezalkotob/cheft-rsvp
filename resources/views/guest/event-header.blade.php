@php
    $siteName = \App\Models\Setting::valueFor('general', 'site_name', config('app.name', 'Cheft'));
    $image = app(\App\Services\BrandingAssetManager::class)->displayImage('login', $siteName);
@endphp
<header class="rsvp-event-header">
    <div class="rsvp-event-identity">
        @if($image)<div class="rsvp-event-logo"><x-ui.brand-image :image="$image" /></div>@endif
        <div class="rsvp-event-text"><h1 title="{{ $invitation->event->title }}">{{ $invitation->event->title }}</h1><p title="{{ $invitation->event->venue }}">{{ $invitation->event->venue }}</p></div>
    </div>
    @can('profile.access')
        <div class="rsvp-event-tools">
            <x-ui.button :href="route('rsvp.mine')" variant="secondary" class="rsvp-invitations-back" :aria-label="__('cheft-rsvp::ui.back_to_invitations')">
                <x-ui.icon name="arrow-back" />
                <span class="rsvp-invitations-back-label">{{ __('cheft-rsvp::ui.back_to_invitations') }}</span>
            </x-ui.button>
        </div>
    @endcan
</header>
