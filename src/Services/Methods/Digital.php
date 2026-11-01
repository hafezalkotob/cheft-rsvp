<?php

namespace Hafezalkotob\CheftRsvp\Services\Methods;

use Hafezalkotob\CheftRsvp\Contracts\InvitationMethod;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Services\Messages;
use Hafezalkotob\CheftRsvp\Services\Reservations;

final class Digital implements InvitationMethod
{
    public function launch(Invitation $i, ?int $addressId): void
    {
        if (blank($i->event->catalog_url)) {
            Reservations::fail('catalog_required');
        }
        app(Messages::class)->schedule($i, 'digital_invitation', now(), 'launch:'.$i->id.':digital:sms');
        if ($i->guest->email_verified_at && filter_var($i->guest->email, FILTER_VALIDATE_EMAIL)) {
            app(Messages::class)->schedule($i, 'digital_invitation', now(), 'launch:'.$i->id.':digital:email', ['channel' => 'email', 'destination' => $i->guest->email]);
        }
    }
}
