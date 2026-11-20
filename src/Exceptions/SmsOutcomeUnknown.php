<?php

namespace Hafezalkotob\CheftRsvp\Exceptions;

/** A submission may have reached the provider; keep its existing OTP valid until expiry. */
final class SmsOutcomeUnknown extends \RuntimeException {}
