<?php

namespace Hafezalkotob\CheftRsvp\Contracts;

use Illuminate\Database\Eloquent\Builder;

/** Optional read-only optimization; authoritative write paths still use levelId with locking. */
interface BatchClubAudience extends ClubAudience
{
    /** @return array<int, int|null> */
    public function levelIds(array $guestIds): array;

    /** Query counterpart of levelId, including whether club eligibility is enabled. */
    public function filterEligible(Builder $users, array $levelIds): void;
}
