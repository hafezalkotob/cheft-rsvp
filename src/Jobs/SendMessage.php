<?php

namespace Hafezalkotob\CheftRsvp\Jobs;

use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Contracts\TrackedSms;
use Hafezalkotob\CheftRsvp\Exceptions\SmsDeferred;
use Hafezalkotob\CheftRsvp\Mail\CatalogInvitation;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Services\MessageContent;
use Hafezalkotob\CheftRsvp\Services\Notifications;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class SendMessage implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 45;

    public function __construct(public int $messageId) {}

    // Keep the lock while waiting or released, including long queue backlogs.
    // Laravel releases it after completion or terminal failure.
    public function uniqueId(): string
    {
        return (string) $this->messageId;
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(Sms $sms): void
    {
        $m = DB::transaction(function (): ?Message {
            $pending = Message::find($this->messageId);
            if (! $pending || $pending->status !== 'queued' || $pending->available_at?->isFuture()) {
                return null;
            }
            $event = Event::whereKey($pending->invitation->event_id)->lockForUpdate()->firstOrFail();
            $i = Invitation::whereKey($pending->invitation_id)->lockForUpdate()->firstOrFail()->load('guest', 'slot', 'checkin');
            $m = Message::whereKey($pending->id)->lockForUpdate()->firstOrFail();
            if ($m->status !== 'queued' || $m->available_at?->isFuture()) {
                return null;
            }
            $i->setRelation('event', $event);
            $m->setRelation('invitation', $i);
            $notifications = app(Notifications::class);
            if (str_starts_with((string) $m->dedupe_key, 'auto:')) {
                $notifications->plan($i);
                $m->refresh();
                if ($m->available_at?->isFuture()) {
                    return null;
                }
                $m->setRelation('invitation', $i);
            }
            $reason = $notifications->skipReason($m);
            if ($reason) {
                $notifications->skip($m, $reason);

                return null;
            }
            if ($at = $notifications->deferUntil($m)) {
                $m->update(['available_at' => $at, 'error' => 'deferred_by_timing']);
                app(Reservations::class)->audit($i, 'message_deferred', ['message_id' => $m->id, 'due_at' => $at->toIso8601String()]);

                return null;
            }
            $m->update(['status' => 'sending', 'error' => null]);

            return $m;
        }, 3);
        if (! $m) {
            return;
        }
        $i = $m->invitation;
        try {
            if ($m->channel === 'email') {
                if (! $i->guest->email_verified_at || ! $m->destination || $m->destination !== $i->guest->email) {
                    app(Notifications::class)->skip($m, 'email_not_verified');

                    return;
                }
                if (in_array(config('mail.default'), ['log', 'array'], true)) {
                    $m->update(['status' => 'failed', 'error' => 'mail_not_configured']);

                    return;
                }
                Mail::to($m->destination)->send(new CatalogInvitation($i));
                $status = 'sent';
            } else {
                $content = app(MessageContent::class);
                $values = $content->values($m);
                $mobile = $content->mobile($m);
                if ($sms instanceof TrackedSms) {
                    $sms->sendTracked('rsvp_'.$m->kind, $mobile, $values, $m->id);
                    $log = $m->fresh()->smsLog;
                    $status = $log?->status ?? 'uncertain';
                    $submittedAt = $log?->deliveries()->whereNotNull('accepted_at')->latest('id')->value('accepted_at');
                } else {
                    $sms->send('rsvp_'.$m->kind, $mobile, $values);
                    $status = 'sent'; // Legacy adapters acknowledge only submission, never delivery.
                }
            }
            $m->update(['status' => $status, 'sent_at' => in_array($status, ['sent', 'accepted', 'delivered', 'unknown', 'undelivered'], true) ? ($submittedAt ?? now()) : null,
                'error' => $status === 'skipped' ? 'channel_disabled' : null]);
        } catch (SmsDeferred $e) {
            $delay = max(1, $e->retryAfter);
            $m->update(['status' => 'queued', 'available_at' => now()->addSeconds($delay), 'error' => 'ApiRateLimited']);
            app(Reservations::class)->audit($i, 'message_deferred', ['message_id' => $m->id, 'reason' => 'api_rate_limited', 'due_at' => $m->available_at->toIso8601String()]);
            $this->release($delay);

            return;
        } catch (Throwable $e) {
            // Unknown provider outcomes must never be retried automatically.
            $status = $m->fresh()->smsLog?->status === 'uncertain' ? 'uncertain' : 'failed';
            $m->update(['status' => $status, 'error' => class_basename($e)]);
            app(Reservations::class)->audit($i, 'message_processed', ['message_id' => $m->id, 'kind' => $m->kind, 'status' => $status]);

            return;
        }
        try {
            app(Reservations::class)->audit($i, 'message_processed', ['message_id' => $m->id, 'kind' => $m->kind, 'status' => $status, 'sms_log_id' => $m->fresh()->sms_log_id]);
            app(Notifications::class)->plan($i);
        } catch (Throwable $error) {
            report($error); // Notification bookkeeping cannot undo a completed external submission.
        }
    }

    public function failed(?Throwable $e): void
    {
        Message::whereKey($this->messageId)->where('status', 'sending')->update(['status' => 'uncertain', 'error' => 'WorkerOutcomeUnknown']);
        Message::whereKey($this->messageId)->where('status', 'queued')->update(['status' => 'failed', 'error' => $e ? class_basename($e) : 'WorkerFailure']);
    }
}
