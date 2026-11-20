<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Events\CollectSmsHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SmsHealth
{
    public function handle(CollectSmsHealth $health): void
    {
        $health->report['rsvp_queue'] = config('cheft-rsvp.queue');
        if (Schema::hasTable('rsvp_messages')) {
            $health->report['rsvp_due'] = DB::table('rsvp_messages')->where('status', 'queued')
                ->where(fn ($query) => $query->whereNull('available_at')->orWhere('available_at', '<=', now()))->count();
        }
    }
}
