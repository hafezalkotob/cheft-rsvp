<?php

namespace Hafezalkotob\CheftRsvp\Contracts;

use Hafezalkotob\CheftRsvp\Models\Invitation;

interface ReceptionSms extends Sms
{
    public function sendReception(Invitation $invitation, string $code, string $challenge): void;
}
