<?php

namespace Hafezalkotob\CheftRsvp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class GuestValidationErrors
{
    public function handle(Request $request, Closure $next)
    {
        // Laravel's exception handler uses this reserved key when flashing validation errors.
        // Override client input so a redirected RSVP form never fills another page's default bag.
        $request->merge(['_error_bag' => 'rsvpGuests']);

        return $next($request);
    }
}
