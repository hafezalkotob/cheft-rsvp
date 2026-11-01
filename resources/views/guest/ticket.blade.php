                <article class="rsvp-ticket" id="rsvp-ticket">
                    <div class="rsvp-ticket-details">
                        <strong>{{ $invitation->companions > 0 ? __('cheft-rsvp::ui.ticket_holder_with_companions', ['name' => $invitation->guest->salutationName()]) : $invitation->guest->salutationName() }}</strong>

                        <p class="rsvp-ticket-slot">{{ $invitation->slot?->label() }}</p>
                        <p class="rsvp-ticket-venue">{{ $invitation->event->venue }}</p>

                        <bdi class="rsvp-code" dir="ltr">
                            {{ $invitation->code }}
                        </bdi>
                    </div>

                    <img
                        src="{{ route('rsvp.guest.qr', $invitation->token) }}"
                        width="280"
                        height="280"
                        alt="{{ __('cheft-rsvp::ui.qr') }}"
                    >
                </article>

                <p class="rsvp-reception-hint field-hint">{{ __('cheft-rsvp::ui.reception_phone_before') }} <bdi class="ui-mobile" dir="ltr">{{ \App\Support\MobileNumber::display($invitation->mobile) }}</bdi> {{ __('cheft-rsvp::ui.reception_phone_after') }}</p>
