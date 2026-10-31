<?php

namespace Hafezalkotob\CheftRsvp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvitationCompanion extends Model
{
    protected $table = 'rsvp_companions';

    protected $guarded = ['id'];

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }
}
