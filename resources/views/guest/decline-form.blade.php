<form method="POST" action="{{ route('rsvp.guest.cancel', $invitation->token) }}" @isset($expiresAt) data-rsvp-cancel-until="{{ $expiresAt->getTimestamp() * 1000 }}" @endisset data-rsvp-confirm="{{ __('cheft-rsvp::ui.cancel_question') }}">
    @csrf
    @if($asDecline ?? true)<input type="hidden" name="decline" value="1">@endif
    <x-ui.button type="submit" variant="secondary">{{ $buttonLabel ?? __('cheft-rsvp::ui.decline') }}</x-ui.button>
</form>
