<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\EventAudit;
use Hafezalkotob\CheftRsvp\Models\Slot;

final class EventChanges
{
    public function audit(Event $event, string $action, array $data = []): void
    {
        EventAudit::create(['event_id' => $event->id, 'actor_id' => auth()->id(), 'action' => $action, 'data' => $data]);
    }

    public function changed(Event $event, array $previous, ?Slot $slot = null): void
    {
        $this->audit($event, $slot ? 'slot_updated' : 'event_updated', ['previous' => $previous, 'current' => $slot ? $slot->only(['id', 'starts_at', 'ends_at', 'enabled', 'capacity', 'is_vip']) + ['levels' => $slot->audienceIds()] : $event->only(array_keys($previous))]);
        $cancelled = $event->status === 'cancelled' && ($previous['status'] ?? null) !== 'cancelled';
        $changed = $slot !== null || collect(['title', 'venue', 'response_deadline', 'change_deadline'])->contains(fn ($key) => array_key_exists($key, $previous) && (string) $previous[$key] !== (string) $event->{$key});
        if (! $cancelled && (! $changed || $event->status !== 'published' || ($previous['status'] ?? 'published') !== 'published')) {
            return;
        }
        $event->increment('revision');
        $kind = $cancelled ? 'event_cancelled' : 'event_changed';
        $event->invitations()->when($slot, fn ($q) => $q->where('slot_id', $slot->id)->where('response', 'confirmed'))
            ->where(fn ($q) => $q->whereNotNull('launched_at')->orWhere('response', 'confirmed'))
            ->when($kind === 'event_changed' && ! $slot, fn ($q) => $q->whereIn('response', ['pending', 'confirmed'])->whereDoesntHave('checkin'))
            ->chunkById(100, function ($rows) use ($event, $slot, $kind): void {
                foreach ($rows as $i) {
                    app(Reservations::class)->audit($i, $kind, ['event_revision' => $event->revision, 'slot_id' => $slot?->id, 'venue' => $event->venue]);
                    if ($kind === 'event_cancelled') {
                        foreach ($i->messages()->where('status', 'queued')->get() as $old) {
                            app(Notifications::class)->skip($old, 'event_closed');
                        }
                    }
                    if ($slot) {
                        app(Notifications::class)->invalidate($i);
                        $i->increment('reservation_revision');
                    }
                    foreach ($i->messages()->where('status', 'queued')->whereIn('kind', ['event_changed', 'event_cancelled'])->get() as $old) {
                        app(Notifications::class)->skip($old, 'obsolete_event');
                    }
                    if (app(Notifications::class)->enabled($kind)) {
                        app(Messages::class)->schedule($i, $kind, now(), 'event:'.$event->id.':'.$event->revision.':'.$i->id, [
                            'event_revision' => $event->revision, 'context' => ['change_key' => $slot ? 'cheft-rsvp::ui.slot_updated' : 'cheft-rsvp::ui.event_updated'],
                        ]);
                    }
                    app(Notifications::class)->plan($i);
                }
            });
    }
}
