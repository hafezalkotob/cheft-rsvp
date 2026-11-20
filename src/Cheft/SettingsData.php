<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Support\SettingsTabData;
use Hafezalkotob\CheftRsvp\Services\Reception;
use Hafezalkotob\CheftRsvp\Services\ReceptionPolicy;

final class SettingsData implements SettingsTabData
{
    public function forSettingsPage(): array
    {
        $policy = app(ReceptionPolicy::class);

        return ['allowStaffCode' => $policy->staffCodeEnabled(), 'allowWithoutRsvp' => $policy->withoutRsvpEnabled(),
            'hasCustomReceptionCode' => $policy->hasCustomCode(),
            'enforceReceptionWindow' => app(Reception::class)->enforcesWindow(),
            'enforceReceptionCompanionLimit' => app(Reception::class)->enforcesCompanionLimit()];
    }
}
