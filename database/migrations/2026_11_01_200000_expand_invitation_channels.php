<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rsvp_events', function (Blueprint $t): void {
            $t->json('default_invitation_methods')->nullable();
            $t->unsignedInteger('delivery_notification_minutes')->default(120);
        });
        Schema::table('rsvp_event_club_levels', fn (Blueprint $t) => $t->json('methods')->nullable());
        Schema::table('rsvp_invitations', fn (Blueprint $t) => $t->json('invitation_methods')->nullable());
        Schema::table('rsvp_messages', function (Blueprint $t): void {
            $t->string('channel', 20)->default('sms');
            $t->text('destination')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('resend_of')->nullable()->index();
            $t->unsignedBigInteger('sms_log_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('rsvp_messages', function (Blueprint $t): void {
            $t->dropIndex(['resend_of']);
            $t->dropIndex(['sms_log_id']);
            $t->dropColumn(['channel', 'destination', 'actor_id', 'resend_of', 'sms_log_id']);
        });
        Schema::table('rsvp_invitations', fn (Blueprint $t) => $t->dropColumn('invitation_methods'));
        Schema::table('rsvp_event_club_levels', fn (Blueprint $t) => $t->dropColumn('methods'));
        Schema::table('rsvp_events', fn (Blueprint $t) => $t->dropColumn(['default_invitation_methods', 'delivery_notification_minutes']));
    }
};
