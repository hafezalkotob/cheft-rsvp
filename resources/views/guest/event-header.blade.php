@php
    $headerEvent = $invitation->event ?? $event;
    $siteName = \App\Models\Setting::valueFor('general', 'site_name', config('app.name', 'Cheft'));
    $isReception = request()->routeIs('rsvp.reception.*');
    $isReceptionLookup = request()->routeIs('rsvp.reception.index');
    $headerTitle = $isReceptionLookup ? __('cheft-rsvp::ui.reception') : $headerEvent->title;
    $headerSubtitle = $isReceptionLookup ? $headerEvent->title : $headerEvent->venue;
    $backUrl = $isReception ? route('rsvp.admin.index') : route('rsvp.mine');
    $backLabel = __($isReception ? 'cheft-rsvp::ui.events' : 'cheft-rsvp::ui.back_to_invitations');
    $cover = request()->routeIs('rsvp.guest.show', 'rsvp.reception.*') ? app(\App\Services\BrandingAssetManager::class)->loginBackgroundUrl() : null;
    $image = app(\App\Services\BrandingAssetManager::class)->displayImage('login', $siteName);
@endphp
<div class="rsvp-event-brand-card">
    @if($cover)
        <div class="rsvp-event-cover" aria-hidden="true">
            <img src="{{ $cover }}" alt="" fetchpriority="high">
        </div>
    @endif
    <header class="rsvp-event-header">
        <div class="rsvp-event-identity">
            @if($image)<div class="rsvp-event-logo"><x-ui.brand-image :image="$image" /></div>@endif
            <div class="rsvp-event-text"><h1 id="rsvp-event-heading" title="{{ $headerTitle }}">{{ $headerTitle }}</h1><p title="{{ $headerSubtitle }}">{{ $headerSubtitle }}</p></div>
        </div>
        @if($isReception || auth()->user()?->can('profile.access'))
            <div class="rsvp-event-tools">
                <x-ui.button :href="$backUrl" variant="secondary" class="rsvp-invitations-back" :aria-label="$backLabel">
                    <x-ui.icon name="arrow-back" />
                    <span class="rsvp-invitations-back-label">{{ $backLabel }}</span>
                </x-ui.button>
            </div>
        @endif
    </header>
</div>
