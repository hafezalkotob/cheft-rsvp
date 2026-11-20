<?php

namespace Hafezalkotob\CheftRsvp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Challenge extends Model
{
    protected $table = 'rsvp_challenges';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'used_at' => 'immutable_datetime'];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['code_hash', 'session_hash'];
}
