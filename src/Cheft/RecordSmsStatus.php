<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Events\SmsStatusChanged;
use App\Models\SmsLog;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Services\Notifications;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Support\Facades\Schema;

final class RecordSmsStatus
{
    public function handle(SmsStatusChanged $event): void
    {
        try {
            if (! Schema::hasTable('rsvp_messages')) {
                return;
            }
            $m = Message::with('invitation')->where('sms_log_id', $event->logId)->first();
            if ($m) {
                $changes = ['status' => $event->status];
                if ($event->status === 'accepted' && ! $m->sent_at) {
                    $changes['sent_at'] = SmsLog::find($event->logId)?->deliveries()->whereNotNull('accepted_at')->latest('id')->value('accepted_at') ?? now();
                }
                $m->update($changes);
                app(Reservations::class)->audit($m->invitation, 'sms_status_changed', [
                    'message_id' => $m->id, 'kind' => $m->kind, 'previous_status' => $event->previous, 'status' => $event->status,
                ]);

                if ($event->status === 'accepted') {
                    app(Notifications::class)->plan($m->invitation);
                }

                return;
            }
            $log = SmsLog::find($event->logId);
            if ($log?->channel === 'rsvp_reception_otp' && preg_match('/^rsvp-invitation:(\\d+)$/', (string) $log->reference, $match)) {
                if ($i = Invitation::find($match[1])) {
                    app(Reservations::class)->audit($i, 'otp_status_changed', ['sms_log_id' => $log->id, 'previous_status' => $event->previous, 'status' => $event->status]);
                }
            }
        } catch (\Throwable $error) {
            // A consumer must never turn an accepted provider request into a send failure.
            report($error);
        }
    }
}
