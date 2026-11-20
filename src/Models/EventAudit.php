<?php

namespace Hafezalkotob\CheftRsvp\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventAudit extends Model
{
    protected $table = 'rsvp_event_audits';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
