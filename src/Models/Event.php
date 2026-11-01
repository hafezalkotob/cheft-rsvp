<?php

namespace Hafezalkotob\CheftRsvp\Models;

use App\Models\ClubLevel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    protected $table = 'rsvp_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['response_deadline' => 'immutable_datetime', 'change_deadline' => 'immutable_datetime', 'restrict_club_levels' => 'boolean', 'default_invitation_methods' => 'array', 'delivery_notification_minutes' => 'integer'];
    }

    public function clubLevels()
    {
        return $this->belongsToMany(ClubLevel::class, 'rsvp_event_club_levels')->withPivot('method', 'methods');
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
