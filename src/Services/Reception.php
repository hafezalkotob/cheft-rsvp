<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\Setting;
use Hafezalkotob\CheftRsvp\Models\Checkin;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\ReceptionEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class Reception
{
    public const MAX_ACTUAL_COMPANIONS = 20;

    public function enforcesCompanionLimit(): bool
    {
        return Setting::valueFor('rsvp', 'enforce_reception_companion_limit', '1') === '1';
    }

    public function enforcesWindow(): bool
    {
        return Setting::valueFor('rsvp', 'enforce_reception_window', '0') === '1';
    }

    public function assertWindow(Invitation $i, Request $request): void
    {
        if ($i->checkin()->exists() || ReceptionEntry::where('event_id', $i->event_id)->where('guest_id', $i->guest_id)->exists()) {
            Reservations::fail('already_checked_in');
        }
        if ($i->response === 'pending') {
            if (! app(ReceptionPolicy::class)->withoutRsvpEnabled()) {
                Reservations::fail('reception_reservation_required');
            }
            if ($this->enforcesWindow() && ! $i->event->slots()->where('enabled', true)
                ->where('starts_at', '<=', now()->addMinutes($i->event->early_minutes))
                ->where('ends_at', '>=', now()->subMinutes($i->event->late_minutes))->exists()) {
                Reservations::fail('reception_window');
            }

            return;
        }
        if ($i->response !== 'confirmed' || ! $i->slot) {
            Reservations::fail('reception_reservation_required');
        }
        $onTime = now()->betweenIncluded(
            $i->slot->starts_at->subMinutes($i->event->early_minutes),
            $i->slot->ends_at->addMinutes($i->event->late_minutes)
        );
        if ($this->enforcesWindow() && ! $onTime) {
            Reservations::fail('reception_window');
        }
    }

    public function checkin(Invitation $invitation, int $companions, bool $exception = false, ?string $reason = null, bool $withoutRsvp = false, array $verification = []): Checkin
    {
        Gate::authorize('rsvp.checkin');

        return DB::transaction(function () use ($invitation, $companions, $exception, $reason, $withoutRsvp, $verification) {
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->event_id);
            $i = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);
            if (auth()->user()) {
                abort_unless(app(OperatorAccess::class)->allows($event, auth()->user()), 403);
            }
            if (! $i->eligible() || $event->status !== 'published') {
                Reservations::fail('guest_unavailable');
            }
            if ($i->checkin()->exists()) {
                Reservations::fail('already_checked_in');
            }
            $timing = 'unreserved';
            if ($i->response === 'confirmed' && $i->slot) {
                $timing = now()->lt($i->slot->starts_at->subMinutes($event->early_minutes)) ? 'early' : (now()->gt($i->slot->ends_at->addMinutes($event->late_minutes)) ? 'late' : 'on_time');
            }
            $enforceCompanions = $this->enforcesCompanionLimit();
            if ($companions < 0 || $companions > self::MAX_ACTUAL_COMPANIONS || ($enforceCompanions && $companions > $event->max_companions)) {
                Reservations::fail('companions_limit');
            }
            if (! $exception) {
                if ($timing === 'unreserved' && (! $withoutRsvp || $i->response !== 'pending')) {
                    Reservations::fail('reception_reservation_required');
                }
                $i->setRelation('event', $event);
                $this->assertWindow($i, request());
                if ($this->enforcesWindow() && $timing !== 'on_time' && $timing !== 'unreserved') {
                    Reservations::fail('reception_window');
                }
                if ($enforceCompanions && $i->response === 'confirmed' && $companions > $i->companions) {
                    Reservations::fail('companions_limit');
                }
            }
            if ($exception) {
                Gate::authorize('rsvp.override');
                if (mb_strlen(trim($reason ?? '')) < 5) {
                    Reservations::fail('exception_reason');
                }
            }
            $c = Checkin::create(['invitation_id' => $i->id, 'operator_id' => auth()->id(), 'slot_id' => $i->response === 'confirmed' ? $i->slot_id : null, 'companions' => $companions, 'arrived_at' => now(), 'timing' => $timing, 'exception' => $exception, 'reason' => $exception ? $reason : null,
                'without_rsvp' => $i->response === 'pending', 'response_at_arrival' => $i->response,
                'verification_method' => $verification['method'] ?? null, 'verified_at' => $verification['verified_at'] ?? null]);
            app(Reservations::class)->audit($i, 'checked_in', ['checkin_id' => $c->id, 'timing' => $timing, 'companions' => $companions, 'exception' => $exception,
                'without_rsvp' => $c->without_rsvp, 'response_at_arrival' => $c->response_at_arrival,
                'verification_method' => $c->verification_method, 'challenge_id' => $verification['challenge_id'] ?? null]);

            app(Notifications::class)->arrived($i, $c);

            return $c;
        }, 3);
    }
}
