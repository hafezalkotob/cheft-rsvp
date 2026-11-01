<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Contracts\InvitationMethod;
use InvalidArgumentException;

final class InvitationMethods
{
    private array $definitions = [];

    public function __construct()
    {
        $this->register('sms', 'cheft-rsvp::ui.sms', Methods\Notice::class);
        $this->register('digital', 'cheft-rsvp::ui.digital', Methods\Digital::class);
        $this->register('printed', 'cheft-rsvp::ui.printed', Methods\Printed::class);
    }

    public function register(string $key, string $label, string $handler): void
    {
        if (! preg_match('/\A[a-z][a-z0-9_]{0,19}\z/', $key) || isset($this->definitions[$key]) || ! is_subclass_of($handler, InvitationMethod::class)) {
            throw new InvalidArgumentException('Invalid invitation method.');
        }
        $this->definitions[$key] = compact('label', 'handler');
    }

    public function all(): array
    {
        return $this->definitions;
    }

    public function keys(): array
    {
        return array_keys($this->definitions);
    }

    public function handler(string $key): InvitationMethod
    {
        return app($this->definitions[$key]['handler'] ?? throw new InvalidArgumentException('Unknown invitation method.'));
    }
}
