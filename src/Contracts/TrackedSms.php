<?php

namespace Hafezalkotob\CheftRsvp\Contracts;

interface TrackedSms extends Sms
{
    public function sendTracked(string $message, string $mobile, array $values, int $messageId): int;
}
