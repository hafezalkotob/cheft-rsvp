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
        $this->moveKey('user_id', 'guest_id');
    }

    public function down(): void
    {
        $this->moveKey('guest_id', 'user_id');
    }

    private function moveKey(string $from, string $to): void
    {
        // SQLite rebuilds this parent when removing its FK. Preserve child records.
        Schema::withoutForeignKeyConstraints(function () use ($from, $to): void {
            Schema::table('rsvp_invitations', function (Blueprint $table) use ($to): void {
                $table->foreignId($to)->nullable()->constrained('users')->nullOnDelete();
            });
            DB::table('rsvp_invitations')->update([$to => DB::raw($from)]);
            // Keep an event_id index available for its foreign key on MySQL.
            Schema::table('rsvp_invitations', fn (Blueprint $table) => $table->unique(['event_id', $to]));
            Schema::table('rsvp_invitations', function (Blueprint $table) use ($from): void {
                $table->dropUnique(['event_id', $from]);
                $table->dropConstrainedForeignId($from);
            });
        });
    }
};
