<?php

namespace Hafezalkotob\CheftRsvp\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ReceptionEntry extends Model
{
    protected $table = 'rsvp_reception_entries';

    protected $guarded = [];

    protected $hidden = ['guest_name', 'mobile', 'reason'];

    protected function casts(): array
    {
        return ['arrived_at' => 'immutable_datetime', 'without_rsvp' => 'boolean',
            'guest_name' => 'encrypted', 'mobile' => 'encrypted', 'reason' => 'encrypted'];
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id')->withTrashed();
    }

    public function slot(): BelongsTo
    {
        return $this->belongsTo(Slot::class);
    }
}
