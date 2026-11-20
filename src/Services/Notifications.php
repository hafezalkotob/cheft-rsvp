<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\User;
use App\Sms\SmsSettings;
use Carbon\CarbonImmutable;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftRsvp\Contracts\BatchClubAudience;
use Hafezalkotob\CheftRsvp\Contracts\ClubAudience;
use Hafezalkotob\CheftRsvp\Models\Checkin;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Illuminate\Support\Facades\DB;

final class Notifications
{
    public const FOLLOWUPS = ['response_reminder', 'response_final', 'no_show', 'feedback', 'day_reminder'];

    public const RESERVATION = ['confirmation', 'attendance_reminder', 'day_reminder', 'no_show', 'reservation_cancelled'];

    public function timing(string $kind): array
    {
        return app(SmsSettings::class)->timing('rsvp_'.$kind);
    }

    public function enabled(string $kind): bool
    {
        return (bool) app(SmsSettings::class)->channel('rsvp_'.$kind)['enabled'];
    }

    public function invalidate(Invitation $i): void
    {
        foreach ($i->messages()->where('status', 'queued')->whereIn('kind', self::RESERVATION)->get() as $message) {
            $this->skip($message, 'obsolete_reservation');
        }
    }

    public function skip(Message $m, string $reason): void
    {
        $m->update(['status' => 'skipped', 'error' => $reason]);
        $m->smsLog()->where('status', 'queued')->update(['status' => 'skipped']);
        app(Reservations::class)->audit($m->invitation, 'message_skipped', ['message_id' => $m->id, 'kind' => $m->kind, 'reason' => $reason]);
    }

    private function ensure(Invitation $i, string $kind, mixed $at, string $key, array $source = [], bool $dispatch = true): ?Message
    {
        if (! $this->enabled($kind)) {
            return null;
        }
        $m = app(Messages::class)->schedule($i, $kind, $at, $key, $source, $dispatch);
        // Pattern timing edits move only unsent automatic messages; sent history is immutable.
        if (! $m->wasRecentlyCreated && $m->status === 'queued' && ! $m->available_at?->equalTo($at)) {
            $m->update(['available_at' => $at]);
        }

        return $m;
    }

    private function initialMessage(Invitation $i): ?Message
    {
        return $i->messages()->whereIn('kind', ['notice_invitation', 'digital_invitation', 'printed_delivery'])
            ->whereNotNull('sent_at')->with('smsLog')->reorder('sent_at')->get()
            ->first(fn ($m) => in_array($m->deliveryStatus(), ['sent', 'accepted', 'delivered', 'unknown'], true));
    }

    public function plan(Invitation $invitation): void
    {
        DB::transaction(function () use ($invitation): void {
            $event = Event::whereKey($invitation->event_id)->lockForUpdate()->firstOrFail();
            $i = Invitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail()->load('slot', 'checkin', 'guest');
            $i->setRelation('event', $event);
            if ($event->status !== 'published' || ! $i->eligible()) {
                return;
            }
            if ($i->response === 'pending' && $i->launched_at && ! $i->checkin) {
                $sent = $this->initialMessage($i);
                if ($sent && (! $event->response_deadline || $event->response_deadline->isFuture())) {
                    $this->ensure($i, 'response_reminder', $sent->sent_at->addHours($this->timing('response_reminder')['delay_hours']), 'auto:response:'.$i->id);
                    if ($event->response_deadline) {
                        $at = $event->response_deadline->subMinutes($this->timing('response_final')['before_minutes']);
                        $this->ensure($i, 'response_final', $at->max($sent->sent_at->addMinutes($this->timing('response_final')['cooldown_minutes'])), 'auto:final:'.$i->id);
                    }
                }
            }
            if ($i->response === 'confirmed' && $i->slot && ! $i->checkin && $i->slot->enabled) {
                $revision = ['reservation_revision' => $i->reservation_revision];
                if ($i->slot->starts_at->isFuture()) {
                    foreach (['attendance_reminder', 'day_reminder'] as $kind) {
                        // A late booking gets its missed reminder immediately, as explicitly requested.
                        $at = $i->slot->starts_at->subMinutes($this->timing($kind)['before_minutes']);
                        if ($kind === 'day_reminder' && $at->lt($i->confirmed_at ?? now())) {
                            continue;
                        }
                        $this->ensure($i, $kind, $at->max($i->confirmed_at ?? now()), 'auto:'.$kind.':'.$i->id.':'.$i->reservation_revision, $revision);
                    }
                }
                $at = $i->slot->ends_at->addMinutes($event->late_minutes + $this->timing('no_show')['delay_minutes']);
                $this->ensure($i, 'no_show', $at, 'auto:no_show:'.$i->id.':'.$i->reservation_revision, $revision);
            }
            if ($i->checkin) {
                $end = $event->slots()->max('ends_at');
                if ($end) {
                    $this->ensure($i, 'feedback', CarbonImmutable::parse($end)->addMinutes($this->timing('feedback')['delay_minutes']), 'auto:feedback:'.$i->checkin->id);
                }
            }
        }, 3);
    }

    public function reconcile(): void
    {
        $enabled = array_filter(array_fill_keys(['response_reminder', 'response_final', 'attendance_reminder', 'day_reminder', 'no_show', 'feedback'], true),
            fn ($value, $kind) => $this->enabled($kind), ARRAY_FILTER_USE_BOTH);
        if ($enabled === []) {
            return;
        }
        Invitation::whereHas('event', fn ($q) => $q->where('status', 'published'))
            ->where(fn ($q) => $q->whereNotNull('launched_at')->orWhere('response', 'confirmed'))
            ->where(function ($q) use ($enabled): void {
                if (isset($enabled['response_reminder']) || isset($enabled['response_final'])) {
                    $q->orWhere(fn ($pending) => $pending->where('response', 'pending')->whereNotNull('launched_at'));
                }
                if (isset($enabled['attendance_reminder']) || isset($enabled['day_reminder']) || isset($enabled['no_show'])) {
                    $q->orWhere(fn ($reserved) => $reserved->where('response', 'confirmed')->whereDoesntHave('checkin')
                        ->whereHas('slot', fn ($slot) => $slot->where('enabled', true)));
                }
                if (isset($enabled['feedback'])) {
                    $q->orWhereHas('checkin');
                }
            })
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $i) {
                    $this->plan($i);
                }
            });
    }

    public function arrived(Invitation $i, Checkin $checkin, bool $deferDispatch = false): void
    {
        $this->invalidate($i);
        $this->ensure($i, 'welcome', now(), 'arrival:welcome:'.$checkin->id, dispatch: ! $deferDispatch);
        $referrer = $i->guest?->referral?->referrer;
        if ($referrer && $referrer->id !== $i->guest_id && ! $referrer->isRestricted() && filled($referrer->mobile)) {
            $this->ensure($i, 'referrer_arrival', now(), 'arrival:referrer:'.$checkin->id, ['recipient_id' => $referrer->id, 'destination' => $referrer->mobile], ! $deferDispatch);
        }
        if (! $deferDispatch) {
            $this->plan($i);
        }
    }

    public function skipReason(Message $m): ?string
    {
        if (! in_array($m->kind, Messages::KINDS, true)) {
            return 'unsupported_message_kind';
        }
        $i = $m->invitation;
        if (! $i?->eligible()) {
            return 'guest_unavailable';
        }
        if ($m->kind === 'event_cancelled') {
            return $i->event->status === 'cancelled' ? null : 'obsolete_event';
        }
        if ($i->event->status !== 'published' && ! ($i->event->status === 'closed' && in_array($m->kind, ['welcome', 'referrer_arrival', 'feedback'], true))) {
            return 'event_closed';
        }
        if (in_array($m->kind, ['printed_delivery', 'digital_invitation', 'notice_invitation', 'response_reminder', 'response_final'], true) && $i->checkin) {
            return 'already_checked_in';
        }
        if (in_array($m->kind, ['printed_delivery', 'digital_invitation', 'notice_invitation'], true)) {
            if ($i->response !== 'pending' || $i->event->response_deadline?->lte(now()) || ! app(EventAudience::class)->allows($i->event, (int) $i->guest_id)) {
                return 'invitation_unavailable';
            }
            if ($m->kind === 'printed_delivery') {
                $shipment = class_exists(Shipment::class) ? Shipment::find($m->shipment_id) : null;
                if (! $shipment || $shipment->status !== 'delivered' || $shipment->revision !== (int) $m->shipment_revision) {
                    return 'obsolete_delivery';
                }
            }
            if ($m->kind === 'digital_invitation' && blank($i->event->catalog_url)) {
                return 'catalog_unavailable';
            }
        }
        if ($m->reservation_revision !== null && $m->reservation_revision !== $i->reservation_revision) {
            return 'obsolete_reservation';
        }
        if ($m->kind === 'referrer_arrival') {
            $user = $m->recipient;
            if (! $user || $user->isRestricted() || $user->mobile !== $m->destination || $user->id === $i->guest_id) {
                return 'recipient_unavailable';
            }

            return $i->checkin ? null : 'not_checked_in';
        }
        if (in_array($m->kind, ['welcome', 'feedback'], true)) {
            return $i->checkin ? null : 'not_checked_in';
        }
        if ($m->kind === 'reservation_cancelled') {
            return in_array($i->response, ['cancelled', 'declined'], true) ? null : 'obsolete_reservation';
        }
        if (in_array($m->kind, ['confirmation', 'attendance_reminder', 'day_reminder', 'no_show'], true)) {
            if ($i->response !== 'confirmed') {
                return 'reservation_unavailable';
            }
            if ($m->kind === 'confirmation') {
                return null;
            } // Legacy issued cards may predate slot assignment.
            if (! $i->slot || ! $i->slot->enabled) {
                return 'reservation_unavailable';
            }
            if ($m->kind !== 'confirmation' && $i->checkin) {
                return 'already_checked_in';
            }
            if (in_array($m->kind, ['attendance_reminder', 'day_reminder'], true) && $i->slot->starts_at->lte(now())) {
                return 'slot_started';
            }
            if ($m->kind === 'no_show' && $i->slot->ends_at->addMinutes($i->event->late_minutes)->gt(now())) {
                return 'not_absent';
            }
        }
        if (in_array($m->kind, ['response_reminder', 'response_final'], true)) {
            if (! $i->launched_at || $i->response !== 'pending') {
                return 'already_answered';
            }
            if (! $this->initialMessage($i)) {
                return 'invitation_not_sent';
            }
            if ($i->event->response_deadline?->lte(now())) {
                return 'deadline_passed';
            }
            if (! app(EventAudience::class)->allows($i->event, (int) $i->guest_id)) {
                return 'event_level_mismatch';
            }
        }

        return null;
    }

    /** Returns a new due time for quiet hours/cooldown/cap; urgent and OTP messages bypass it. */
    public function deferUntil(Message $m): mixed
    {
        if (! in_array($m->kind, self::FOLLOWUPS, true)) {
            return null;
        }
        $timing = $this->timing($m->kind);
        $local = now($m->invitation->event->timezone)->toImmutable();
        $start = $timing['quiet_start'];
        $end = $timing['quiet_end'];
        $hour = $local->hour;
        $quiet = $start !== $end && ($start > $end ? $hour >= $start || $hour < $end : $hour >= $start && $hour < $end);
        if ($quiet) {
            $at = $local->setTime($end, 0);

            return ($at->lte($local) ? $at->addDay() : $at)->utc();
        }
        User::whereKey($m->invitation->guest_id)->lockForUpdate()->first();
        $others = Message::whereKeyNot($m->id)->whereIn('kind', self::FOLLOWUPS)->whereIn('status', ['sent', 'accepted', 'delivered', 'sending', 'uncertain'])
            ->whereHas('invitation', fn ($q) => $q->where('guest_id', $m->invitation->guest_id));
        $recent = (clone $others)->orderByRaw('COALESCE(sent_at, updated_at) DESC')->first();
        if ($recent && $timing['cooldown_minutes'] > 0) {
            $at = ($recent->sent_at ?? $recent->updated_at)->addMinutes($timing['cooldown_minutes']);
            if ($at->isFuture()) {
                return $at;
            }
        }
        if ((clone $others)->where(fn ($q) => $q->where('sent_at', '>=', $local->startOfDay()->utc())->orWhere(fn ($q) => $q->whereNull('sent_at')->where('updated_at', '>=', $local->startOfDay()->utc())))->count() >= $timing['daily_limit']) {
            return $local->addDay()->setTime($end, 0)->utc();
        }

        return null;
    }

    private function targets(Event $event, string $kind)
    {
        $query = $event->invitations()->whereDoesntHave('checkin')->with('event', 'guest', 'slot');
        if ($kind === 'response_reminder') {
            $query->whereNotNull('launched_at')->where('response', 'pending');
        } else {
            $query->where('response', 'confirmed')->whereHas('slot', fn ($q) => $q->where('ends_at', '<=', now()->subMinutes($event->late_minutes)));
        }

        return $query;
    }

    public function preview(Event $event): array
    {
        $counts = ['response_reminder' => 0, 'no_show' => 0];
        if ($event->status !== 'published') {
            return $counts;
        }
        $audience = app(ClubAudience::class);
        if ($event->restrict_club_levels && ! $audience instanceof BatchClubAudience) {
            return $this->legacyPreview($event);
        }
        foreach (array_keys($counts) as $kind) {
            $query = $this->eligibleTargets($event, $kind);
            // Mirror skipReason with SQL EXISTS; a hidden dialog must not hydrate the entire event.
            $counts[$kind] = $query->count();
        }

        return $counts;
    }

    /** SQL equivalent of skipReason for built-in/batch audience adapters. */
    private function eligibleTargets(Event $event, string $kind)
    {
        $audience = app(ClubAudience::class);
        $query = $this->targets($event, $kind)->whereHas('guest', fn ($guest) => $guest
            ->whereNull('restricted_at')->whereColumn('users.mobile', 'rsvp_invitations.mobile'));
        if ($kind === 'response_reminder') {
            if ($event->response_deadline?->lte(now())) {
                return $query->whereRaw('1 = 0');
            }
            $statuses = ['sent', 'accepted', 'delivered', 'unknown'];
            $query->whereHas('messages', fn ($messages) => $messages
                ->whereIn('kind', ['notice_invitation', 'digital_invitation', 'printed_delivery'])
                ->whereNotNull('sent_at')->where(function ($state) use ($statuses): void {
                    $state->where(fn ($sms) => $sms->where('channel', 'sms')
                        ->whereHas('smsLog', fn ($log) => $log->whereIn('status', $statuses)))
                        ->orWhere(fn ($legacy) => $legacy->where(fn ($q) => $q->where('channel', '!=', 'sms')->orWhereDoesntHave('smsLog'))
                            ->whereIn('status', $statuses));
                }));
            if ($event->restrict_club_levels) {
                $ids = $event->clubLevels()->where('is_active', true)->pluck('club_levels.id')->all();
                $query->whereHas('guest', fn ($guest) => $audience->filterEligible($guest, $ids));
            }
        } else {
            $query->whereHas('slot', fn ($slot) => $slot->where('enabled', true));
        }

        return $query;
    }

    /** Preserve adapters with application-specific eligibility until they opt into batch queries. */
    private function legacyPreview(Event $event): array
    {
        $counts = ['response_reminder' => 0, 'no_show' => 0];
        foreach (array_keys($counts) as $kind) {
            $this->targets($event, $kind)->chunkById(100, function ($rows) use ($kind, &$counts): void {
                foreach ($rows as $i) {
                    $probe = new Message(['kind' => $kind, 'reservation_revision' => $i->reservation_revision]);
                    $probe->setRelation('invitation', $i);
                    if ($this->skipReason($probe) === null) {
                        $counts[$kind]++;
                    }
                }
            });
        }

        return $counts;
    }

    public function manual(Event $event, string $kind, string $requestKey, mixed $at): int
    {
        abort_unless(in_array($kind, ['response_reminder', 'no_show'], true), 422);
        if (! $this->enabled($kind)) {
            Reservations::fail('notification_disabled');
        }

        return DB::transaction(function () use ($event, $kind, $requestKey, $at): int {
            $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($e->status !== 'published') {
                Reservations::fail('event_closed');
            }
            $legacy = $e->restrict_club_levels && ! app(ClubAudience::class) instanceof BatchClubAudience;
            $query = $legacy ? $this->targets($e, $kind) : $this->eligibleTargets($e, $kind)->withoutEagerLoads();
            $count = 0;
            $actorId = auth()->id();
            $query->chunkById(100, function ($rows) use ($legacy, $kind, $requestKey, $at, $actorId, &$count): void {
                if ($legacy) {
                    $rows = $rows->filter(function ($i) use ($kind): bool {
                        $probe = new Message(['kind' => $kind, 'reservation_revision' => $i->reservation_revision]);
                        $probe->setRelation('invitation', $i);

                        return $this->skipReason($probe) === null;
                    });
                }
                $count += app(Messages::class)->scheduleManualBatch($rows, $kind, $at, $requestKey, $actorId);
            });

            return $count;
        }, 3);
    }
}
