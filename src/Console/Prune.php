<?php

namespace Hafezalkotob\CheftRsvp\Console;

use Hafezalkotob\CheftRsvp\Models\Challenge;
use Illuminate\Console\Command;

final class Prune extends Command
{
    protected $signature = 'cheft-rsvp:prune';

    protected $description = 'Remove expired OTP challenges older than one day';

    public function handle(): int
    {
        $count = Challenge::where('expires_at', '<', now()->subDay())->delete();
        $this->info((string) $count);

        return self::SUCCESS;
    }
}
