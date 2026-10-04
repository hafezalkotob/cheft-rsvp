<?php

namespace Hafezalkotob\CheftRsvp\Models;

use Illuminate\Database\Eloquent\Model;

class Audit extends Model
{
    protected $table = 'rsvp_audits';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
