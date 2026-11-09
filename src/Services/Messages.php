<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Illuminate\Support\Facades\DB;

final class Messages
{
    public function schedule(Invitation $i, string $kind, mixed $at, string $key, array $source = []): Message
    {
        $message = Message::firstOrCreate(['dedupe_key' => $key], $source + ['invitation_id' => $i->id, 'kind' => $kind, 'available_at' => $at, 'actor_id' => auth()->id()]);
        if ($message->wasRecentlyCreated && $message->available_at->lte(now())) {
            SendMessage::dispatch($message->id)->onQueue(config('cheft-rsvp.queue'))->afterCommit();
        }

        return $message;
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
                if (! in_array($message->kind, ['invitation', 'notice_invitation', 'digital_invitation', 'printed_delivery'], true) || ! $confirmed) {
                    Reservations::fail('resend_confirm_required');
                }
            }
            $sameOperation = $i->messages()->where('channel', $message->channel)->where('kind', $message->kind);
            if ((clone $sameOperation)->whereIn('status', ['queued', 'sending'])->exists() || (clone $sameOperation)->whereNotNull('resend_of')->where('created_at', '>', now()->subMinute())->exists()) {
                Reservations::fail('otp_wait');
            }
            $source = ['channel' => $message->channel, 'resend_of' => $message->id, 'shipment_id' => $message->shipment_id, 'shipment_revision' => $message->shipment_revision];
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
