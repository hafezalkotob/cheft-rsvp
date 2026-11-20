<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Contracts\BatchSmsSource;
use App\Contracts\SmsReviewSource;
use App\Models\SmsLog;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Services\MessageContent;
use Hafezalkotob\CheftRsvp\Services\Notifications;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SmsSource implements BatchSmsSource, SmsReviewSource
{
    public function jobClass(): string
    {
        return SendMessage::class;
    }

    public function handles(object $row): bool
    {
        return str_starts_with((string) $row->channel, 'rsvp_') && preg_match('/^rsvp-message:[0-9]+$/', (string) $row->reference);
    }

    private function fromPayload(array $payload): ?Message
    {
        preg_match('/s:9:"messageId";i:(\\d+)/', $payload['data']['command'] ?? '', $matches);

        return isset($matches[1]) ? Message::with('invitation.event', 'recipient')->find($matches[1]) : null;
    }

    public function queuedRow(object $job, array $payload): ?object
    {
        return $this->queuedRows([['job' => $job, 'payload' => $payload]])[$job->id] ?? null;
    }

    public function queuedRows(array $jobs): array
    {
        $ids = [];
        foreach ($jobs as $entry) {
            if (preg_match('/s:9:"messageId";i:(\d+)/', $entry['payload']['data']['command'] ?? '', $match)) {
                $ids[$entry['job']->id] = (int) $match[1];
            }
        }
        $messages = Message::whereKey(array_values($ids))->where('channel', 'sms')->where('status', 'queued')
            ->with('invitation.event', 'recipient.identityProfile')->get()->keyBy('id');
        if ($messages->isEmpty()) {
            return [];
        }
        $keys = $messages->keys()->map(fn ($id) => 'rsvp-message:'.$id);
        $recorded = SmsLog::whereIn('operation_key', $keys)->pluck('operation_key')->flip();
        $result = [];
        foreach ($jobs as $entry) {
            $job = $entry['job'];
            $m = $messages->get($ids[$job->id] ?? null);
            if (! $m || ! $m->invitation || $recorded->has('rsvp-message:'.$m->id)) {
                continue;
            }
            $result[$job->id] = (object) [
                'source' => 'job', 'id' => $job->id, 'log' => null, 'source_id' => $m->id,
                'created_at' => Carbon::createFromTimestamp($job->created_at), 'status' => 'queued',
                'channel' => 'rsvp_'.$m->kind, 'module' => 'rsvp', 'provider' => null,
                'recipient' => $m->recipient?->displayName() ?? $m->invitation->guest_name,
                'mobile' => app(MessageContent::class)->mobile($m), 'reference' => 'rsvp-message:'.$m->id,
                'attempts' => $job->attempts,
            ];
        }

        return $result;
    }

    public function cancelQueued(array $payload): void
    {
        if ($m = $this->fromPayload($payload)) {
            Event::whereKey($m->invitation->event_id)->lockForUpdate()->firstOrFail();
            Invitation::whereKey($m->invitation_id)->lockForUpdate()->firstOrFail();
            abort_unless(Message::whereKey($m->id)->where('status', 'queued')->update(['status' => 'cancelled', 'error' => 'cancelled_by_admin']) === 1, 409);
            app(Reservations::class)->audit($m->invitation, 'message_cancelled', ['message_id' => $m->id, 'kind' => $m->kind, 'reason' => 'cancelled_by_admin']);
        }
    }

    public function resend(SmsLog $log): void
    {
        DB::transaction(function () use ($log): void {
            $source = Message::where('sms_log_id', $log->id)->firstOrFail();
            Event::whereKey($source->invitation->event_id)->lockForUpdate()->firstOrFail();
            Invitation::whereKey($source->invitation_id)->lockForUpdate()->firstOrFail();
            $m = Message::whereKey($source->id)->lockForUpdate()->firstOrFail();
            $currentLog = SmsLog::whereKey($log->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($currentLog->status, ['failed', 'undelivered'], true), 422);
            abort_unless($m->channel === 'sms' && app(Notifications::class)->skipReason($m) === null, 422);
            if ($m->kind === 'confirmation') {
                abort_unless((int) $m->invitation->messages()->where('kind', 'confirmation')->value('id') === (int) $m->id, 422);
            }
            $m->update(['status' => 'queued', 'available_at' => now(), 'error' => null]);
            $currentLog->update(['status' => 'queued']);
            app(Reservations::class)->audit($m->invitation, 'message_retry_requested', ['message_id' => $m->id, 'kind' => $m->kind]);
            SendMessage::dispatch($m->id)->onQueue(config('cheft-rsvp.queue'))->afterCommit();
        }, 3);
    }

    public function canSendReviewed(SmsLog $log): bool
    {
        $m = Message::with('invitation.event', 'invitation.slot', 'invitation.checkin', 'recipient')->where('sms_log_id', $log->id)->first();
        if (! $m || $m->channel !== 'sms' || 'rsvp_'.$m->kind !== $log->channel
            || app(MessageContent::class)->mobile($m) !== $log->mobile
            || app(Notifications::class)->skipReason($m) !== null
            || app(Notifications::class)->deferUntil($m) !== null) {
            return false;
        }

        return $m->kind !== 'confirmation'
            || (int) $m->invitation->messages()->where('kind', 'confirmation')->value('id') === (int) $m->id;
    }

    public function values(object $row): array
    {
        preg_match('/^rsvp-message:(\\d+)$/', (string) $row->reference, $match);
        $m = isset($match[1]) ? Message::with('invitation.event', 'recipient')->find($match[1]) : null;
        if (! $m?->invitation?->event || $m->channel !== 'sms' || 'rsvp_'.$m->kind !== $row->channel || app(MessageContent::class)->mobile($m) !== $row->mobile) {
            return [];
        }

        return app(MessageContent::class)->values($m);
    }
}
