<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;

final class EventAudience
{
    public function allows(Event $event, int $guestId, bool $lock = false): bool
    {
        if (! $event->restrict_club_levels) {
            return true;
        }
        $levelId = app(SlotAudience::class)->levelId($guestId, $lock);

        return $levelId !== null && $event->clubLevels()->where('club_levels.id', $levelId)->exists();
    }

    public function methods(Event $event, int $guestId): array
    {
        $id = app(SlotAudience::class)->levelId($guestId);
        $rule = $id ? $event->clubLevels()->where('club_levels.id', $id)->first()?->pivot : null;
        $methods = $rule?->methods ? json_decode($rule->methods, true) : null;

        return $methods ?: ($rule ? [$rule->method] : ($event->default_invitation_methods ?: [$event->default_invitation_method ?? 'sms']));
    }

    public function method(Event $event, int $guestId): string
    {
        $id = app(SlotAudience::class)->levelId($guestId);

        return ($id ? $event->clubLevels()->where('club_levels.id', $id)->first()?->pivot->method : null) ?? $event->default_invitation_method ?? 'sms';
    }

    public function mayReserve(Invitation $i, Event $event): bool
    {
        // Issued cards are not automatically invalidated by a later membership change.
        return $i->response === 'confirmed' || $this->allows($event, (int) $i->guest_id, true);
    }
}
