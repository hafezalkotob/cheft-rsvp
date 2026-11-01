<?php

namespace Hafezalkotob\CheftRsvp\Services\Methods;

use Hafezalkotob\CheftRsvp\Contracts\InvitationMethod;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Services\Messages;

final class Notice implements InvitationMethod
{
    public function launch(Invitation $i, ?int $addressId): void
    {
        app(Messages::class)->schedule($i, 'notice_invitation', now(), 'launch:'.$i->id.':sms');
    }
}
