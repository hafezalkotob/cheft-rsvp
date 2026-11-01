<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\ClubLevel;
use App\Models\User as GuestAccount;
use App\Models\UserClubMembership;
use App\Services\Community\CommunityFeatures;
use Hafezalkotob\CheftRsvp\Models\Slot;

final class SlotAudience
{
    public function levelId(int $guestId, bool $lock = false): ?int
    {
        if (! app(CommunityFeatures::class)->club()) {
            return null;
        }
        // Match the core membership writer's user -> level lock order.
        if ($lock && ! GuestAccount::query()->whereKey($guestId)->lockForUpdate()->first()) {
            return null;
        }
        $membership = UserClubMembership::query()->where('user_id', $guestId)->first();
        if (! $membership) {
            return null;
        }
        $level = ClubLevel::query()->whereKey($membership->club_level_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();

        return $level?->is_active ? (int) $level->id : null;
    }

    public function allows(Slot $slot, int $guestId): bool
    {
        $ids = $slot->audienceIds();

        return $ids === [] || in_array($this->levelId($guestId, true), $ids, true);
    }
}
