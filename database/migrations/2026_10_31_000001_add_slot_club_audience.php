<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rsvp_slots', function (Blueprint $table): void {
            $table->foreignId('club_level_id')->nullable()->constrained('club_levels')->restrictOnDelete();
            $table->boolean('has_booking_history')->default(false);
        });
        DB::table('rsvp_slots')->where('reserved', '>', 0)->update(['has_booking_history' => true]);
        foreach (['rsvp_invitations', 'rsvp_checkins'] as $table) {
            DB::table('rsvp_slots')->whereIn('id', DB::table($table)->whereNotNull('slot_id')->select('slot_id'))->update(['has_booking_history' => true]);
        }
        // Preserve cancelled/moved bookings too, without database-specific JSON expressions.
        DB::table('rsvp_audits')->select('id', 'data')->orderBy('id')->chunkById(250, function ($rows): void {
            $ids = [];
            foreach ($rows as $row) {
                $data = json_decode($row->data ?? '{}', true);
                foreach ([$data['slot_id'] ?? null, $data['previous']['slot_id'] ?? null] as $id) {
                    if (is_numeric($id) && (int) $id > 0) {
                        $ids[] = (int) $id;
                    }
                }
            }
            if ($ids !== []) {
                DB::table('rsvp_slots')->whereIn('id', array_unique($ids))->update(['has_booking_history' => true]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('rsvp_slots', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('club_level_id');
            $table->dropColumn('has_booking_history');
        });
    }
};
