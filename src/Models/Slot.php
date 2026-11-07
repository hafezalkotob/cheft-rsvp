<?php

namespace Hafezalkotob\CheftRsvp\Models;

use App\Models\ClubLevel;
use App\Support\DatePresenter;
use Hafezalkotob\CheftRsvp\Services\SlotAudience;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Slot extends Model
{
    protected $table = 'rsvp_slots';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'enabled' => 'boolean', 'is_vip' => 'boolean', 'capacity' => 'integer', 'reserved' => 'integer', 'has_booking_history' => 'boolean'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function clubLevels(): BelongsToMany
    {
        return $this->belongsToMany(ClubLevel::class, 'rsvp_slot_club_levels', 'slot_id', 'club_level_id');
    }

    public function audienceIds(): array
    {
        return $this->clubLevels()->orderBy('club_levels.id')->pluck('club_levels.id')->map(fn ($id) => (int) $id)->all();
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public function checkins(): HasMany
    {
        return $this->hasMany(Checkin::class);
    }

    public function scopeForGuest(Builder $query, int $guestId): void
    {
        $levelId = app(SlotAudience::class)->levelId($guestId);
        $query->where(function ($query) use ($levelId): void {
            $query->whereDoesntHave('clubLevels');
            if ($levelId !== null) {
                $query->orWhereHas('clubLevels', fn ($levels) => $levels->where('club_levels.id', $levelId));
            }
        });
    }

    public function label(): string
    {
        $presenter = app(DatePresenter::class);

        $startDate = $presenter->date($this->starts_at);
        $endDate = $presenter->date($this->ends_at);

        if ($startDate === $endDate) {
            return __('cheft-rsvp::ui.slot_label_single', [
                'date' => $presenter->longDate($this->starts_at),
                'start' => $presenter->compactTime($this->starts_at),
                'end' => $presenter->compactTime($this->ends_at),
            ]);
        }

        return __('cheft-rsvp::ui.slot_label_multi', [
            'start_date' => $presenter->longDate($this->starts_at),
            'end_date' => $presenter->longDate($this->ends_at),
            'start' => $presenter->compactTime($this->starts_at),
            'end' => $presenter->compactTime($this->ends_at),
        ]);
    }
}
