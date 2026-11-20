<?php

namespace Hafezalkotob\CheftRsvp\Models;

use App\Models\SmsLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    protected $table = 'rsvp_messages';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sent_at' => 'immutable_datetime', 'available_at' => 'immutable_datetime', 'destination' => 'encrypted', 'context' => 'encrypted:array', 'reservation_revision' => 'integer', 'event_revision' => 'integer'];
    }

    public function smsLog(): BelongsTo
    {
        return $this->belongsTo(SmsLog::class, 'sms_log_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }

    public function deliveryStatus(): string
    {
        return $this->channel === 'sms' && $this->smsLog ? $this->smsLog->status : $this->status;
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }
}
