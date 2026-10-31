<?php

namespace Hafezalkotob\CheftRsvp\Models;

use App\Models\ClubLevel;
use App\Support\DatePresenter;
use Hafezalkotob\CheftRsvp\Services\SlotAudience;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Slot extends Model
{
    protected $table = 'rsvp_slots';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'enabled' => 'boolean', 'capacity' => 'integer', 'reserved' => 'integer', 'club_level_id' => 'integer', 'has_booking_history' => 'boolean'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function clubLevel(): BelongsTo
    {
        return $this->belongsTo(ClubLevel::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public function checkins(): HasMany
    {
        return $this->hasMany(Checkin::class);
    }

    public function scopeForUser(Builder $query, int $userId): void
    {
        $levelId = app(SlotAudience::class)->levelId($userId);
        $query->where(function ($query) use ($levelId): void {
            $query->whereNull('club_level_id');
            if ($levelId !== null) {
                $query->orWhere('club_level_id', $levelId);
            }
        });
    }

    public function label(): string
    {
        $presenter = app(DatePresenter::class);

        $startDate = $presenter->date($this->starts_at);
        $endDate = $presenter->date($this->ends_at);

        $startTime = $presenter->time($this->starts_at);
        $endTime = $presenter->time($this->ends_at);

        if ($startDate === $endDate) {
            return $startDate.' '.$startTime.' — '.$endTime;
        }

        return $startDate.' '.$startTime
            .' — '.$endDate.' '.$endTime;
    }
}
