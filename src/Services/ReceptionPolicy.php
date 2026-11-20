<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Hash;

final class ReceptionPolicy
{
    public function staffCodeEnabled(): bool
    {
        return Setting::valueFor('rsvp', 'allow_staff_code', '1') === '1';
    }

    public function withoutRsvpEnabled(): bool
    {
        return Setting::valueFor('rsvp', 'allow_without_rsvp', '1') === '1';
    }

    public function hasCustomCode(): bool
    {
        return filled(Setting::valueFor('rsvp', 'reception_staff_code_hash'));
    }

    public function matchesStaffCode(string $code): bool
    {
        if (! $this->staffCodeEnabled()) {
            return false;
        }
        $hash = Setting::valueFor('rsvp', 'reception_staff_code_hash');

        return filled($hash) ? Hash::check($code, $hash) : hash_equals('000000', $code);
    }

    public function codeVersion(): string
    {
        return hash('sha256', Setting::valueFor('rsvp', 'reception_staff_code_hash', 'default:000000'));
    }
}
