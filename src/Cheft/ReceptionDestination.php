<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Contracts\LoginDestination;
use App\Models\User;

final class ReceptionDestination implements LoginDestination
{
    public function destination(User $user): ?string
    {
        return $user->can('rsvp.checkin') && ! $user->can('rsvp.manage') && ! $user->can('panel.access')
            ? route('rsvp.admin.index') : null;
    }
}
