<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;

final class Messages
{
    public function queue(Invitation $i, string $kind): Message
    {
        $m = Message::create(['invitation_id' => $i->id, 'kind' => $kind]);
        SendMessage::dispatch($m->id)->onQueue(config('cheft-rsvp.queue'))->afterCommit();

        return $m;
    }
}
