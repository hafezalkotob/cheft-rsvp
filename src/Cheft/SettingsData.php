<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Models\Role;
use App\Support\SettingsTabData;

final class SettingsData implements SettingsTabData
{
    public function forSettingsPage(): array
    {
        return ['rsvpRoles' => Role::with('permissions')->get()];
    }
}
