<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Events\AttendanceChanged;
use Hafezalkotob\CheftRsvp\Models\Audit;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Slot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Reservations
{
    public static function fail(string $key): never
    {
        throw ValidationException::withMessages(['rsvp' => __('cheft-rsvp::ui.'.$key)]);
    }

    public function reserve(Invitation $invitation, int $slotId, int $companions, ?array $guests = null): Invitation
    {
        return DB::transaction(function () use ($invitation, $slotId, $companions, $guests) {
            // Every event mutation takes this lock first: same ordering prevents deadlocks.
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->event_id);
            $i = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);
            $this->assertEditable($i, $event);
            if ($companions < 0 || $companions > $event->max_companions) {
                self::fail('companions_limit');
            }
            $slot = Slot::query()->where('event_id', $event->id)->lockForUpdate()->findOrFail($slotId);
            if (! $slot->enabled || now()->gte($slot->starts_at)) {
                self::fail('slot_unavailable');
            }
            if (! app(SlotAudience::class)->allows($slot, (int) $i->guest_id)) {
                self::fail('slot_level_mismatch');
            }
            if ($guests !== null && count($guests) !== $companions) {
                self::fail('companion_details_required');
            }
            $sameGuests = $guests === null || $i->guests()->get()->map->only(['first_name', 'last_name', 'phone'])->values()->all() === array_values($guests);
            if ($i->response === 'confirmed' && (int) $i->slot_id === $slotId && $i->companions === $companions && $sameGuests) {
                return $i->fresh(['event', 'slot']);
            }
            app(Notifications::class)->invalidate($i);
            $old = ['slot_id' => $i->slot_id, 'companions' => $i->companions, 'response' => $i->response];
            $credit = $i->response === 'confirmed' && $i->slot_id === $slot->id ? 1 + $i->companions : 0;
            $seats = 1 + $companions;
            if ($slot->reserved - $credit + $seats > $slot->capacity) {
                self::fail('capacity_full');
            }
            if ($i->response === 'confirmed' && $i->slot_id) {
                Slot::query()->whereKey($i->slot_id)->decrement('reserved', 1 + $i->companions);
            }
            Slot::query()->whereKey($slot->id)->increment('reserved', $seats, ['has_booking_history' => true]);
            $i->update(['response' => 'confirmed', 'slot_id' => $slot->id, 'companions' => $companions, 'confirmed_at' => now(), 'reservation_revision' => $i->reservation_revision + 1]);
            if ($guests !== null) {
                $i->guests()->delete();
                foreach ($guests as $position => $guest) {
                    $i->guests()->create($guest + ['position' => $position]);
                }
            }
            $this->audit($i, 'reserved', ['previous' => $old, 'slot_id' => $slot->id, 'companions' => $companions]);
            app(Messages::class)->schedule($i, 'confirmation', now(), 'reservation:'.$i->id.':'.$i->reservation_revision, ['reservation_revision' => $i->reservation_revision]);
            app(Notifications::class)->plan($i);

            return $i->fresh(['event', 'slot']);
        }, 3);
    }

    public function cancel(Invitation $invitation, bool $decline = false): void
    {
        DB::transaction(function () use ($invitation, $decline) {
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->event_id);
            $i = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);
            $this->assertEditable($i, $event, true);
            $old = ['slot_id' => $i->slot_id, 'companions' => $i->companions, 'response' => $i->response];
            if ($i->response === 'confirmed' && $i->slot_id) {
                Slot::query()->whereKey($i->slot_id)->decrement('reserved', 1 + $i->companions);
            }
            app(Notifications::class)->invalidate($i);
            $i->update(['response' => $decline ? 'declined' : 'cancelled', 'slot_id' => null, 'companions' => 0, 'reservation_revision' => $i->reservation_revision + 1]);
            $i->guests()->delete();
            $this->audit($i, $decline ? 'declined' : 'cancelled', ['previous' => $old]);
            if (app(Notifications::class)->enabled('reservation_cancelled')) {
                app(Messages::class)->schedule($i, 'reservation_cancelled', now(), 'cancel:'.$i->id.':'.$i->reservation_revision, ['reservation_revision' => $i->reservation_revision]);
            }
        }, 3);
    }

    public function assertEditable(Invitation $i, Event $event, bool $cancelling = false): void
    {
        if (! $i->eligible()) {
            self::fail('guest_unavailable');
        }
        if (! $cancelling && ! app(EventAudience::class)->mayReserve($i, $event)) {
            self::fail('event_level_mismatch');
        }
        if ($event->status !== 'published') {
            self::fail('event_closed');
        }
        if ($i->checkin()->exists()) {
            self::fail('already_checked_in');
        }
        $deadline = $i->confirmed_at ? ($event->change_deadline ?? $event->response_deadline) : $event->response_deadline;
        if ($deadline && now()->gt($deadline)) {
            self::fail('deadline_passed');
        }
        if ($i->response === 'confirmed' && $i->slot && now()->gte($cancelling ? $i->slot->ends_at : $i->slot->starts_at)) {
            self::fail('deadline_passed');
        }
    }

    public function audit(Invitation $i, string $action, array $data = []): void
    {
        Audit::create(['invitation_id' => $i->id, 'actor_id' => auth()->id(), 'action' => $action, 'data' => $data]);
        event(new AttendanceChanged($i->id, $action, $data));
    }
}
