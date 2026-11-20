<?php

namespace Hafezalkotob\CheftRsvp\Models;

use App\Models\User as GuestAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Invitation extends Model
{
    protected $table = 'rsvp_invitations';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['confirmed_at' => 'immutable_datetime', 'companions' => 'integer', 'guest_id' => 'integer', 'launched_at' => 'immutable_datetime', 'invitation_methods' => 'array', 'reservation_revision' => 'integer'];
    }

    protected $hidden = ['token', 'card_token'];

    public function guests(): HasMany
    {
        return $this->hasMany(InvitationCompanion::class)->orderBy('position');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(GuestAccount::class, 'guest_id');
    }

    public function slot(): BelongsTo
    {
        return $this->belongsTo(Slot::class);
    }

    public function checkin(): HasOne
    {
        return $this->hasOne(Checkin::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->latest('id');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(Audit::class)->latest('id');
    }

    public function eligible(): bool
    {
        return $this->guest && ! $this->guest->isRestricted() && $this->guest->mobile === $this->mobile;
    }

    public function attendance(): string
    {
        if ($this->checkin) {
            return $this->checkin->timing;
        }
        if ($this->response === 'confirmed' && $this->slot && now()->gt($this->slot->ends_at->addMinutes($this->event->late_minutes))) {
            return 'absent';
        }

        return 'not_arrived';
    }
}
