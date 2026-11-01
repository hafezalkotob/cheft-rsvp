<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;

final class Messages
{
    public function schedule(Invitation $i, string $kind, mixed $at, string $key, array $source = []): Message
    {
        $message = Message::firstOrCreate(['dedupe_key' => $key], $source + ['invitation_id' => $i->id, 'kind' => $kind, 'available_at' => $at]);
        if ($message->wasRecentlyCreated && $message->available_at->lte(now())) {
            SendMessage::dispatch($message->id)->onQueue(config('cheft-rsvp.queue'))->afterCommit();
        }
        return $message;
    }

    public function queue(Invitation $i, string $kind): Message
    {
        $m = Message::create(['invitation_id' => $i->id, 'kind' => $kind]);
        SendMessage::dispatch($m->id)->onQueue(config('cheft-rsvp.queue'))->afterCommit();

        return $m;
    }
}
