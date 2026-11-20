<?php

namespace Hafezalkotob\CheftRsvp\Models;

use App\Models\ClubLevel;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    protected $table = 'rsvp_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['reception_team_managed' => 'boolean', 'response_deadline' => 'immutable_datetime', 'change_deadline' => 'immutable_datetime', 'restrict_club_levels' => 'boolean', 'default_invitation_methods' => 'array', 'delivery_notification_minutes' => 'integer', 'catalog_private' => 'boolean', 'revision' => 'integer'];
    }

    public function clubLevels()
    {
        return $this->belongsToMany(ClubLevel::class, 'rsvp_event_club_levels')->withPivot('method', 'methods');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(EventAudit::class)->latest('id');
    }

    public function operators()
    {
        return $this->belongsToMany(User::class, 'rsvp_event_operators');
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
