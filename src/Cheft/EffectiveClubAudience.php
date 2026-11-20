<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Models\User;
use App\Payments\ClubPurchases;
use App\Services\Community\CommunityFeatures;
use Hafezalkotob\CheftRsvp\Contracts\BatchClubAudience;
use Illuminate\Database\Eloquent\Builder;

final class EffectiveClubAudience implements BatchClubAudience
{
    public function levelId(int $guestId, bool $lock = false): ?int
    {
        if (! app(CommunityFeatures::class)->club()) {
            return null;
        }
        $user = User::whereKey($guestId)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $level = $user?->effectiveClubLevel();

        return $level?->is_active ? (int) $level->id : null;
    }

    public function levelIds(array $guestIds): array
    {
        $levels = array_fill_keys($guestIds, null);
        if (! app(CommunityFeatures::class)->club()) {
            return $levels;
        }
        foreach (User::whereKey($guestIds)->with('clubMembership.level', 'activePaidClubMemberships.level')->get() as $user) {
            $level = $user->effectiveClubLevel();
            $levels[$user->id] = $level?->is_active ? (int) $level->id : null;
        }

        return $levels;
    }

    public function filterEligible(Builder $users, array $levelIds): void
    {
        if (! app(CommunityFeatures::class)->club()) {
            $users->whereRaw('1 = 0');

            return;
        }
        $this->filter($users, $levelIds);
    }

    public function filter(Builder $users, array $levelIds): void
    {
        if (! $levelIds) {
            $users->whereRaw('1 = 0');

            return;
        }
        $users->where(function ($query) use ($levelIds): void {
            foreach ($levelIds as $id) {
                $query->orWhere(function ($candidate) use ($id): void {
                    app(ClubPurchases::class)->filterEffectiveLevel($candidate, (int) $id);
                });
            }
        });
    }
}
