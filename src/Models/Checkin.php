<?php

namespace Hafezalkotob\CheftRsvp\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Checkin extends Model
{
    protected $table = 'rsvp_checkins';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['arrived_at' => 'immutable_datetime', 'verified_at' => 'immutable_datetime', 'exception' => 'boolean', 'without_rsvp' => 'boolean'];
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id')->withTrashed();
    }

    public function slot(): BelongsTo
    {
        return $this->belongsTo(Slot::class);
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }
}
