<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Sms\SmsManager;
use Hafezalkotob\CheftRsvp\Contracts\TrackedSms;
use Hafezalkotob\CheftRsvp\Models\Message;

final class CheftSms implements TrackedSms
{
    public function sendTracked(string $message, string $mobile, array $values, int $messageId): int
    {
        $context = ['operation_key' => 'rsvp-message:'.$messageId, 'reference' => 'rsvp-message:'.$messageId];
        $manager = app(SmsManager::class);
        $log = $manager->record($message, $mobile, $context);
        Message::whereKey($messageId)->update(['sms_log_id' => $log->id]);
        $manager->send($message, $mobile, $values, $context);

        return $log->id;
    }

    public function send(string $message, string $mobile, array $values): void
    {
        app(SmsManager::class)->send($message, $mobile, $values);
    }
}
