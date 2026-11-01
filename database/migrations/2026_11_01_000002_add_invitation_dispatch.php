<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rsvp_events', function (Blueprint $t): void {
            $t->boolean('restrict_club_levels')->default(false);
            $t->string('default_invitation_method', 20)->default('sms');
            $t->text('catalog_url')->nullable();
        });
        Schema::create('rsvp_event_club_levels', function (Blueprint $t): void {
            $t->foreignId('event_id')->constrained('rsvp_events')->cascadeOnDelete();
            $t->foreignId('club_level_id')->constrained('club_levels')->restrictOnDelete();
            $t->string('method', 20)->default('sms');
            $t->primary(['event_id', 'club_level_id']);
        });
        Schema::table('rsvp_invitations', function (Blueprint $t): void {
            $t->string('invitation_method', 20)->nullable();
            $t->timestamp('launched_at')->nullable();
        });
        Schema::table('rsvp_messages', function (Blueprint $t): void {
            $t->timestamp('available_at')->nullable()->index();
            $t->string('dedupe_key', 100)->nullable()->unique();
            $t->unsignedBigInteger('shipment_id')->nullable();
            $t->unsignedInteger('shipment_revision')->nullable();
        });
        // Existing invitation SMS records are already dispatched; do not launch them again.
        DB::table('rsvp_messages')->where('kind', 'invitation')->orderBy('id')->chunkById(200, function ($messages): void {
            foreach ($messages as $message) {
                DB::table('rsvp_invitations')->where('id', $message->invitation_id)->whereNull('launched_at')
                    ->update(['launched_at' => $message->created_at, 'invitation_method' => 'sms']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('rsvp_messages', function (Blueprint $t): void {
            $t->dropIndex(['available_at']);
            $t->dropUnique(['dedupe_key']);
        });
        Schema::table('rsvp_messages', fn (Blueprint $t) => $t->dropColumn(['available_at', 'dedupe_key', 'shipment_id', 'shipment_revision']));
        Schema::table('rsvp_invitations', fn (Blueprint $t) => $t->dropColumn(['invitation_method', 'launched_at']));
        Schema::dropIfExists('rsvp_event_club_levels');
        Schema::table('rsvp_events', fn (Blueprint $t) => $t->dropColumn(['restrict_club_levels', 'default_invitation_method', 'catalog_url']));
    }
};
