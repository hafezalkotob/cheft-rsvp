<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rsvp_events', function (Blueprint $table): void {
            // Preserve untouched legacy role-based events; explicit team edits never reopen them.
            $table->boolean('reception_team_managed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('rsvp_events', fn (Blueprint $table) => $table->dropColumn('reception_team_managed'));
    }
};
