<?php

namespace Hafezalkotob\CheftRsvp\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class AttendanceChanged implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly int $invitationId, public readonly string $action, public readonly array $data = []) {}
}
