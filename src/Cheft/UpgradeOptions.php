<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Models\User;
use App\Payments\PaymentSettings;
use App\Services\Community\CommunityFeatures;
use Hafezalkotob\CheftRsvp\Models\Event;

final class UpgradeOptions
{
    public function forEvent(Event $event, ?User $user): ?array
    {
        if (! $user || ! $user->can('profile.access') || ! app(CommunityFeatures::class)->club() || ! app(PaymentSettings::class)->enabled() || ! $event->restrict_club_levels) {
            return null;
        }
        $current = $user->effectiveClubLevel();
        $levels = $event->clubLevels()->where('is_active', true)->whereHas('plans', fn ($q) => $q->where('is_active', true))->orderBy('position')->orderBy('club_levels.id')->get()
            ->filter(fn ($level) => ! $current || [$level->position, $level->id] > [$current->position, $current->id]);

        return $levels->isEmpty() ? null : ['levels' => $levels->modelKeys(), 'level' => $levels->first()->id];
    }
}
