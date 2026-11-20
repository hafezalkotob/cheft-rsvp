<?php

namespace Hafezalkotob\CheftRsvp\Contracts;

use Illuminate\Database\Eloquent\Builder;

interface ClubAudience
{
    public function levelId(int $guestId, bool $lock = false): ?int;

    public function filter(Builder $users, array $levelIds): void;
}
