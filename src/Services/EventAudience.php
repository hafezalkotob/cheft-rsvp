<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;

final class EventAudience
{
    public function allows(Event $event, int $userId, bool $lock = false): bool
    {
        if (! $event->restrict_club_levels) {
            return true;
        }
        $levelId = app(SlotAudience::class)->levelId($userId, $lock);

        return $levelId !== null && $event->clubLevels()->where('club_levels.id', $levelId)->exists();
    }

    public function method(Event $event, int $userId): string
    {
        $id = app(SlotAudience::class)->levelId($userId);

        return ($id ? $event->clubLevels()->where('club_levels.id', $id)->first()?->pivot->method : null) ?? $event->default_invitation_method ?? 'sms';
    }

    public function mayReserve(Invitation $i, Event $event): bool
    {
        // Issued cards are not automatically invalidated by a later membership change.
        return $i->response === 'confirmed' || $this->allows($event, (int) $i->user_id, true);
    }
}
