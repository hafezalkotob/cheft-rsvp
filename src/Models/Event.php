<?php

namespace Hafezalkotob\CheftRsvp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    protected $table = 'rsvp_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['response_deadline' => 'immutable_datetime', 'change_deadline' => 'immutable_datetime'];
    }

    public function slots(): HasMany
    {
        return $this->hasMany(Slot::class)->orderBy('starts_at');
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }
}
