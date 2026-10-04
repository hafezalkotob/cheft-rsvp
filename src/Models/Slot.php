<?php

namespace Hafezalkotob\CheftRsvp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Slot extends Model
{
    protected $table = 'rsvp_slots';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'enabled' => 'boolean', 'capacity' => 'integer', 'reserved' => 'integer'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function label(): string
    {
        $presenter = app(\App\Support\DatePresenter::class);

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
