<?php

namespace Hafezalkotob\CheftRsvp\Contracts;

interface Sms
{
    public function send(string $message, string $mobile, array $values): void;
}
