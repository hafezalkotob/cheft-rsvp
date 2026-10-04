<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Models\Checkin;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class Reception
{
    public function checkin(Invitation $invitation, int $companions, bool $exception = false, ?string $reason = null): Checkin
    {
        return DB::transaction(function () use ($invitation, $companions, $exception, $reason) {
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->event_id);
            $i = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);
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
            $needsException = $timing !== 'on_time' || $companions > $i->companions;
            if ($companions < 0 || $companions > $event->max_companions) {
                Reservations::fail('companions_limit');
            }
            if ($exception || $needsException) {
                Gate::authorize('rsvp.override');
                if (! $exception || mb_strlen(trim($reason ?? '')) < 5) {
                    Reservations::fail('exception_reason');
                }
            }
            $c = Checkin::create(['invitation_id' => $i->id, 'operator_id' => auth()->id(), 'slot_id' => $i->response === 'confirmed' ? $i->slot_id : null, 'companions' => $companions, 'arrived_at' => now(), 'timing' => $timing, 'exception' => $exception, 'reason' => $exception ? $reason : null]);
            app(Reservations::class)->audit($i, 'checked_in', ['checkin_id' => $c->id, 'timing' => $timing, 'companions' => $companions, 'exception' => $exception]);

            return $c;
        }, 3);
    }
}
