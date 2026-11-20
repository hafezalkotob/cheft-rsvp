<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\User;
use Hafezalkotob\CheftRsvp\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class OperatorAccess
{
    public function assignedAnywhere(User $user): bool
    {
        return DB::table('rsvp_event_operators')->where('user_id', $user->id)->exists();
    }

    public function allows(Event $event, User $user): bool
    {
        if ($user->trashed() || $user->isRestricted() || ! $user->can('rsvp.checkin')) {
            return false;
        }

        return $user->isSuperAdmin() || $event->operators()->whereKey($user->id)->exists()
            || (! $event->reception_team_managed && $user->hasPermission('rsvp.checkin') && ! $event->operators()->exists());
    }

    public function filter(Builder $events, User $user): void
    {
        if (! $user->isSuperAdmin()) {
            $events->where(function ($q) use ($user): void {
                $q->whereHas('operators', fn ($users) => $users->where('users.id', $user->id));
                if ($user->hasPermission('rsvp.checkin')) {
                    $q->orWhere(fn ($legacy) => $legacy->where('reception_team_managed', false)->whereDoesntHave('operators'));
                }
            });
        }
    }
}
