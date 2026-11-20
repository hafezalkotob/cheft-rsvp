<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Contracts\BatchClubAudience;
use Hafezalkotob\CheftRsvp\Contracts\ClubAudience;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;

final class EventAudience
{
    /** Read-only presentation data for the current page, never cached across requests or writes. */
    public function forGuests(Event $event, array $guestIds): array
    {
        $guestIds = array_values(array_unique(array_map('intval', $guestIds)));
        $audience = app(ClubAudience::class);
        $levels = $audience instanceof BatchClubAudience ? $audience->levelIds($guestIds)
            : array_combine($guestIds, array_map(fn ($id) => $audience->levelId($id), $guestIds));
        $rules = $event->loadMissing('clubLevels')->clubLevels->keyBy('id');
        $result = [];
        foreach ($guestIds as $id) {
            $levelId = $levels[$id] ?? null;
            $rule = $levelId !== null ? $rules->get($levelId)?->pivot : null;
            $methods = $rule?->methods ? json_decode($rule->methods, true) : null;
            $result[$id] = [
                'allowed' => ! $event->restrict_club_levels || ($levelId !== null && $rules->has($levelId)),
                'methods' => $methods ?: ($rule ? [$rule->method] : ($event->default_invitation_methods ?: [$event->default_invitation_method ?? 'sms'])),
            ];
        }

        return $result;
    }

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
