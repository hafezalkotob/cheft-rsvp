<?php

namespace Hafezalkotob\CheftRsvp\Mail;

use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Mail\Mailable;

final class CatalogInvitation extends Mailable
{
    public function __construct(public Invitation $invitation) {}

    public function build(): static
    {
        return $this->subject(__('cheft-rsvp::ui.catalog_email_subject', ['event' => $this->invitation->event->title]))->view('cheft-rsvp::mail.catalog');
    }
}
