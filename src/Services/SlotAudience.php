<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Contracts\ClubAudience;
use Hafezalkotob\CheftRsvp\Models\Slot;

final class SlotAudience
{
    public function levelId(int $guestId, bool $lock = false): ?int
    {
        return app(ClubAudience::class)->levelId($guestId, $lock);
    }

    public function allows(Slot $slot, int $guestId): bool
    {
        $ids = $slot->audienceIds();

        return $ids === [] || in_array($this->levelId($guestId, true), $ids, true);
    }
}
