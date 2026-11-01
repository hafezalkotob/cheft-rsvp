<!doctype html><html lang="{{ str_replace('_','-',app()->getLocale()) }}" dir="{{ str_starts_with(app()->getLocale(),'fa') ? 'rtl':'ltr' }}"><body>
<p>{{ $invitation->guest_name }}</p>
<p>{{ __('cheft-rsvp::ui.catalog_email_subject',['event'=>$invitation->event->title]) }}</p>
<p><a href="{{ route('rsvp.guest.catalog',$invitation->event_id) }}">{{ __('cheft-rsvp::ui.view_catalog') }}</a></p>
<p><a href="{{ route('rsvp.mine') }}">{{ __('cheft-rsvp::ui.respond_invitation') }}</a></p>
</body></html>
