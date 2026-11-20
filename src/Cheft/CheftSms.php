<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Sms\SmsDeliveryException;
use App\Sms\SmsManager;
use Hafezalkotob\CheftRsvp\Contracts\ReceptionSms;
use Hafezalkotob\CheftRsvp\Contracts\TrackedSms;
use Hafezalkotob\CheftRsvp\Exceptions\SmsDeferred;
use Hafezalkotob\CheftRsvp\Exceptions\SmsOutcomeUnknown;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;

final class CheftSms implements ReceptionSms, TrackedSms
{
    public function sendTracked(string $message, string $mobile, array $values, int $messageId): int
    {
        $context = ['operation_key' => 'rsvp-message:'.$messageId, 'reference' => 'rsvp-message:'.$messageId];
        $manager = app(SmsManager::class);
        $log = $manager->record($message, $mobile, $context);
        Message::whereKey($messageId)->update(['sms_log_id' => $log->id]);
        $this->sendCore($message, $mobile, $values, $context);

        return $log->id;
    }

    public function sendReception(Invitation $invitation, string $code, string $challenge): void
    {
        try {
            $this->sendCore(config('cheft-rsvp.otp_message'), $invitation->mobile, ['code' => $code], [
                'operation_key' => 'rsvp-otp:'.$challenge, 'reference' => 'rsvp-invitation:'.$invitation->id, 'user_id' => $invitation->guest_id,
            ]);
        } catch (SmsDeliveryException $error) {
            if ($error->uncertain) {
                throw new SmsOutcomeUnknown('Reception OTP submission outcome unknown.', previous: $error);
            }
            throw $error;
        }
    }

    public function send(string $message, string $mobile, array $values): void
    {
        $this->sendCore($message, $mobile, $values);
    }

    private function sendCore(string $message, string $mobile, array $values, array $context = []): void
    {
        try {
            app(SmsManager::class)->send($message, $mobile, $values, $context);
        } catch (SmsDeliveryException $error) {
            if ($error->retryAfter !== null && ! $error->uncertain) {
                throw new SmsDeferred($error->retryAfter, $error);
            }
            throw $error;
        }
    }
}
