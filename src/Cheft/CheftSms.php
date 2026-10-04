<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Sms\SmsManager;
use Hafezalkotob\CheftRsvp\Contracts\Sms;

final class CheftSms implements Sms
{
    public function send(string $message, string $mobile, array $values): void
    {
        app(SmsManager::class)->send($message, $mobile, $values);
    }
}
