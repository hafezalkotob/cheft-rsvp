<?php

namespace Hafezalkotob\CheftRsvp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Checkin extends Model
{
    protected $table = 'rsvp_checkins';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['arrived_at' => 'immutable_datetime', 'exception' => 'boolean'];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }
}
