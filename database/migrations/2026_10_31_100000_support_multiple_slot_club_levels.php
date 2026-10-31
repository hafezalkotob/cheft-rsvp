<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('rsvp_slot_club_levels', function (Blueprint $table): void {
            $table->foreignId('slot_id')->constrained('rsvp_slots')->cascadeOnDelete();
            $table->foreignId('club_level_id')->constrained('club_levels')->restrictOnDelete();
            $table->primary(['slot_id', 'club_level_id']);
        });
        DB::table('rsvp_slots')->whereNotNull('club_level_id')->orderBy('id')->chunkById(250, function ($rows): void {
            DB::table('rsvp_slot_club_levels')->insert($rows->map(fn ($row) => ['slot_id' => $row->id, 'club_level_id' => $row->club_level_id])->all());
        });
        $alter = fn () => Schema::table('rsvp_slots', fn (Blueprint $table) => $table->dropConstrainedForeignId('club_level_id'));
        if (DB::getDriverName() === 'sqlite') {
            // SQLite rebuilds this parent table to remove its old foreign key.
            // Avoid cascading deletes of the new audience mappings during rebuild.
            Schema::withoutForeignKeyConstraints($alter);
        } else {
            $alter();
        }
    }

    public function down(): void
    {
        // Never silently widen or narrow a multi-level audience on rollback.
        if (DB::table('rsvp_slot_club_levels')->select('slot_id')->groupBy('slot_id')->havingRaw('COUNT(*) > 1')->first()) {
            throw new RuntimeException('Multiple club levels are assigned to a slot. Reduce each slot to one level before rolling back.');
        }
        $alter = fn () => Schema::table('rsvp_slots', fn (Blueprint $table) => $table->foreignId('club_level_id')->nullable()->constrained('club_levels')->restrictOnDelete());
        if (DB::getDriverName() === 'sqlite') {
            Schema::withoutForeignKeyConstraints($alter);
        } else {
            $alter();
        }
        DB::table('rsvp_slot_club_levels')->orderBy('slot_id')->chunk(250, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('rsvp_slots')->where('id', $row->slot_id)->update(['club_level_id' => $row->club_level_id]);
            }
        });
        Schema::dropIfExists('rsvp_slot_club_levels');
    }
};
