@push('styles')
    <link rel="stylesheet" media="print" href="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/ticket-print.css') }}">
@endpush

@php
    $printSiteName = \App\Models\Setting::translatedValueFor('general', 'site_name', __('panel.brand'));
    $printBrand = app(\App\Services\BrandingAssetManager::class);
    $printLogo = $printBrand->displayImage('sidebar', $printSiteName) ?? $printBrand->displayImage('login', $printSiteName);
@endphp

<div id="rsvp-print-sheet">
    <header class="rsvp-ticket-print-brand" hidden>
        @if ($printLogo)
            <x-ui.brand-image :image="array_replace($printLogo, ['alt' => ''])" />
        @endif
        <h2>{{ __('cheft-rsvp::ui.attendance_card_title', ['event' => $invitation->event->title]) }}</h2>
    </header>
    <article class="rsvp-ticket" id="rsvp-ticket">
        <div class="rsvp-ticket-details">
            <span class="rsvp-eyebrow">{{ __('cheft-rsvp::ui.ticket_holder_label') }}</span>
            <strong class="rsvp-ticket-holder">{{ $invitation->companions > 0 ? __('cheft-rsvp::ui.ticket_holder_with_companions', ['name' => $invitation->guest->salutationName()]) : $invitation->guest->salutationName() }}</strong>

            <p class="rsvp-ticket-slot"><x-ui.icon name="clock" /><span>{{ $invitation->slot?->label() }}</span></p>
            <p class="rsvp-ticket-venue"><x-ui.icon name="location" /><span>{{ $invitation->event->venue }}</span></p>
            @if ($invitation->companions > 0)
                <p class="rsvp-ticket-print-companions" hidden>{{ trans_choice('cheft-rsvp::ui.ticket_print_companions', $invitation->companions) }}</p>
            @endif

        </div>

        <div class="rsvp-ticket-entry">
            <span class="rsvp-eyebrow">{{ __('cheft-rsvp::ui.ticket_code_label') }}</span>
            <bdi class="rsvp-code" dir="ltr">
                {{ $invitation->code }}
            </bdi>
        </div>

        <div class="rsvp-ticket-scan">
            <img
                src="{{ route('rsvp.guest.qr', $invitation->token) }}"
                width="280"
                height="280"
                alt="{{ __('cheft-rsvp::ui.qr') }}"
            >
        </div>
        <p class="rsvp-ticket-scan-hint">{{ __('cheft-rsvp::ui.ticket_scan_hint') }}</p>
    </article>

    @if($verified)
        <p class="rsvp-reception-hint field-hint">{{ __('cheft-rsvp::ui.reception_phone_before') }} <bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($invitation->mobile) }}</bdi> {{ __('cheft-rsvp::ui.reception_phone_after') }}</p>
    @endif
</div>
