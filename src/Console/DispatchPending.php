<?php

namespace Hafezalkotob\CheftRsvp\Console;

use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Message;
use Illuminate\Console\Command;

final class DispatchPending extends Command
{
    protected $signature = 'cheft-rsvp:dispatch-pending';

    protected $description = 'Recover queued outbox messages after a queue dispatch interruption';

    public function handle(): int
    {
        app(\Hafezalkotob\CheftRsvp\Services\InvitationDispatch::class)->recoverDeliveries();
        $count = 0;
        Message::where('status', 'queued')->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', now()))->where('created_at', '<', now()->subMinute())->chunkById(200, function ($messages) use (&$count) {
            foreach ($messages as $message) {
                SendMessage::dispatch($message->id)->onQueue(config('cheft-rsvp.queue'));
                $count++;
            }
        });
        $this->info('Queued '.$count.' pending messages. Sending/failed messages were not retried.');

        return self::SUCCESS;
    }
}
