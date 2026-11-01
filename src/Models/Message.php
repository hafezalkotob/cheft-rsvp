<?php

namespace Hafezalkotob\CheftRsvp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    protected $table = 'rsvp_messages';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sent_at' => 'immutable_datetime', 'available_at' => 'immutable_datetime'];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }
}
