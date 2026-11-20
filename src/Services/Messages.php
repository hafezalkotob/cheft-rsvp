<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftRsvp\Events\AttendanceChanged;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Audit;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class Messages
{
    public const KINDS = ['confirmation', 'notice_invitation', 'digital_invitation', 'printed_delivery',
        'response_reminder', 'response_final', 'attendance_reminder', 'day_reminder', 'no_show',
        'welcome', 'referrer_arrival', 'event_changed', 'event_cancelled', 'reservation_cancelled', 'feedback'];

    public function schedule(Invitation $i, string $kind, mixed $at, string $key, array $source = [], bool $dispatch = true): Message
    {
        $message = Message::firstOrCreate(['dedupe_key' => $key], $source + ['invitation_id' => $i->id, 'kind' => $kind, 'available_at' => $at, 'actor_id' => auth()->id()]);
        if ($message->wasRecentlyCreated) {
            app(Reservations::class)->audit($i, 'message_scheduled', ['message_id' => $message->id, 'kind' => $kind, 'due_at' => $message->available_at?->toIso8601String(), 'source' => $source['context']['source'] ?? (str_starts_with($key, 'auto:') ? 'scheduled' : 'action')]);
        }
        if ($dispatch && $message->wasRecentlyCreated && $message->available_at->lte(now())) {
            SendMessage::dispatch($message->id)->onQueue(config('cheft-rsvp.queue'))->afterCommit();
        }

        return $message;
    }

    /** Caller holds the event lock; the recurring dispatcher drains this durable outbox. */
    public function scheduleManualBatch(Collection $invitations, string $kind, mixed $at, string $requestKey, ?int $actorId): int
    {
        $pending = [];
        foreach ($invitations as $i) {
            $key = 'manual:'.$i->event_id.':'.$kind.':'.$actorId.':'.$requestKey.':'.$i->id;
            $pending[$key] = $i;
        }
        if ($pending === []) {
            return 0;
        }
        $existing = Message::whereIn('dedupe_key', array_keys($pending))->pluck('dedupe_key')->all();
        $pending = array_diff_key($pending, array_flip($existing));
        if ($pending === []) {
            return 0;
        }
        $rows = [];
        foreach ($pending as $key => $i) {
            // Use model casts, especially encrypted context, before the bulk insert.
            $m = new Message(['dedupe_key' => $key, 'invitation_id' => $i->id, 'kind' => $kind,
                'available_at' => $at, 'actor_id' => $actorId, 'reservation_revision' => $i->reservation_revision,
                'context' => ['source' => 'manual']]);
            $m->updateTimestamps();
            $rows[] = $m->getAttributes();
        }
        Message::insert($rows);
        $audits = [];
        $events = [];
        foreach (Message::whereIn('dedupe_key', array_keys($pending))->get() as $m) {
            $data = ['message_id' => $m->id, 'kind' => $kind, 'due_at' => $m->available_at?->toIso8601String(), 'source' => 'manual'];
            $audit = new Audit(['invitation_id' => $m->invitation_id, 'actor_id' => $actorId, 'action' => 'message_scheduled', 'data' => $data]);
            $audit->updateTimestamps();
            $audits[] = $audit->getAttributes();
            $events[] = new AttendanceChanged($m->invitation_id, 'message_scheduled', $data);
        }
        Audit::insert($audits);
        foreach ($events as $event) {
            event($event);
        }

        // Never dispatch per-recipient jobs in the web request: a sync queue would send inline.
        return count($rows);
    }

    public function retryableConfirmation(Invitation $invitation): ?Message
    {
        if ($invitation->response !== 'confirmed' || ! $invitation->eligible() || $invitation->event->status !== 'published') {
            return null;
        }

        $latest = $invitation->messages()->where('kind', 'confirmation')->where('channel', 'sms')->with('smsLog')->first();

        return $latest?->status === 'failed' && $latest->smsLog?->status === 'failed' ? $latest : null;
    }

    public function resend(Message $message, string $key, bool $confirmed): Message
    {
        return DB::transaction(function () use ($message, $key, $confirmed) {
            $i = Invitation::whereKey($message->invitation_id)->lockForUpdate()->firstOrFail();
            if ($existing = Message::where('dedupe_key', 'resend:'.$key)->first()) {
                abort_unless($existing->resend_of === $message->id && (int) $existing->actor_id === (int) auth()->id(), 409);

                return $existing;
            }
            if ($message->kind === 'confirmation') {
                if (! $confirmed || $this->retryableConfirmation($i)?->id !== $message->id) {
                    Reservations::fail('confirmation_resend_unavailable');
                }
            } else {
                if (! $i->eligible() || $i->event->status !== 'published' || $i->response !== 'pending' || ($i->event->response_deadline && $i->event->response_deadline->lte(now()))) {
                    Reservations::fail('guest_unavailable');
                }
                if (! app(EventAudience::class)->allows($i->event, (int) $i->guest_id)) {
                    Reservations::fail('event_level_mismatch');
                }
                if (! in_array($message->kind, ['notice_invitation', 'digital_invitation', 'printed_delivery'], true) || ! $confirmed) {
                    Reservations::fail('resend_confirm_required');
                }
            }
            $sameOperation = $i->messages()->where('channel', $message->channel)->where('kind', $message->kind);
            if ((clone $sameOperation)->whereIn('status', ['queued', 'sending'])->exists() || (clone $sameOperation)->whereNotNull('resend_of')->where('created_at', '>', now()->subMinute())->exists()) {
                Reservations::fail('otp_wait');
            }
            $source = ['reservation_revision' => $message->reservation_revision, 'channel' => $message->channel, 'resend_of' => $message->id, 'shipment_id' => $message->shipment_id, 'shipment_revision' => $message->shipment_revision];
            if ($message->kind === 'printed_delivery') {
                $shipment = class_exists(Shipment::class) ? Shipment::whereKey($message->shipment_id)->lockForUpdate()->first() : null;
                if (! $shipment || $shipment->source_type !== 'rsvp_invitation' || (int) $shipment->source_id !== (int) $i->id || $shipment->status !== 'delivered' || ! $shipment->delivered_at) {
                    Reservations::fail('delivery_required');
                }
                // Explicit resend uses the current valid delivery. Automatic correction stays silent.
                $source['shipment_revision'] = $shipment->revision;
            }
            if ($message->channel === 'email') {
                if (! $i->guest->email_verified_at || ! filter_var($i->guest->email, FILTER_VALIDATE_EMAIL)) {
                    Reservations::fail('verified_email_required');
                }
                $source['destination'] = $i->guest->email;
            }
            $new = $this->schedule($i, $message->kind, now(), 'resend:'.$key, $source);
            app(Reservations::class)->audit($i, 'invitation_resent', ['message_id' => $new->id, 'resend_of' => $message->id, 'channel' => $message->channel]);

            return $new;
        }, 3);
    }

    public function queue(Invitation $i, string $kind): Message
    {
        $m = Message::create(['invitation_id' => $i->id, 'kind' => $kind, 'actor_id' => auth()->id()]);
        SendMessage::dispatch($m->id)->onQueue(config('cheft-rsvp.queue'))->afterCommit();

        return $m;
    }
}
