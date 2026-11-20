<?php

namespace Hafezalkotob\CheftRsvp\Exceptions;

use RuntimeException;
use Throwable;

/** The transport did not accept this send; reschedule without repeating uncertain sends. */
final class SmsDeferred extends RuntimeException
{
    public function __construct(public readonly int $retryAfter, ?Throwable $previous = null)
    {
        parent::__construct('SMS transport capacity temporarily unavailable.', 0, $previous);
    }
}
