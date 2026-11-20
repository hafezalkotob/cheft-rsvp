<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sms_channels')) {
            DB::table('sms_channels')->where('name', 'rsvp_invitation')->delete();
        }
        if (Schema::hasTable('rsvp_messages')) {
            DB::table('rsvp_messages')->where('kind', 'invitation')->whereIn('status', ['queued', 'failed'])
                ->update(['status' => 'skipped', 'error' => 'unsupported_message_kind', 'updated_at' => now()]);
        }
        if (Schema::hasTable('sms_logs')) {
            DB::table('sms_logs')->where('channel', 'rsvp_invitation')->where('status', 'queued')
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Removed transport settings and cancelled sends are intentionally not restored.
    }
};
