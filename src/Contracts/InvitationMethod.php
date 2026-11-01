<?php

namespace Hafezalkotob\CheftRsvp\Contracts;

use Hafezalkotob\CheftRsvp\Models\Invitation;

interface InvitationMethod
{
    public function launch(Invitation $invitation, ?int $addressId): void;
}
