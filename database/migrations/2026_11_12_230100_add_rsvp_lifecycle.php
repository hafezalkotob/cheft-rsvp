<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rsvp_events', function (Blueprint $table): void {
            $table->string('invitation_mode', 16)->default('manual');
            $table->boolean('catalog_private')->default(false);
            $table->unsignedInteger('revision')->default(1);
        });
        Schema::table('rsvp_invitations', function (Blueprint $table): void {
            $table->unsignedInteger('reservation_revision')->default(0);
        });
        Schema::table('rsvp_messages', function (Blueprint $table): void {
            $table->unsignedInteger('reservation_revision')->nullable();
            $table->unsignedInteger('event_revision')->nullable();
            $table->foreignId('recipient_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('context')->nullable();
            $table->index(['kind', 'status', 'available_at'], 'rsvp_lifecycle_due_index');
        });
        if (Schema::hasTable('sms_channels')) {
            $otp = DB::table('sms_channels')->where('name', 'otp')->first();
            if ($otp) {
                DB::table('sms_channels')->insertOrIgnore([
                    'name' => 'rsvp_reception_otp', 'enabled' => true, 'provider' => $otp->provider, 'patterns' => $otp->patterns, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        Schema::create('rsvp_event_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained('rsvp_events')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80);
            $table->json('data')->nullable();
            $table->timestamps();
        });
        Schema::create('rsvp_event_operators', function (Blueprint $table): void {
            $table->foreignId('event_id')->constrained('rsvp_events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['event_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rsvp_event_operators');
        Schema::dropIfExists('rsvp_event_audits');
        Schema::table('rsvp_messages', function (Blueprint $table): void {
            $table->dropIndex('rsvp_lifecycle_due_index');
            $table->dropConstrainedForeignId('recipient_id');
            $table->dropColumn(['reservation_revision', 'event_revision', 'context']);
        });
        Schema::table('rsvp_invitations', fn (Blueprint $table) => $table->dropColumn('reservation_revision'));
        Schema::table('rsvp_events', fn (Blueprint $table) => $table->dropColumn(['invitation_mode', 'catalog_private', 'revision']));
    }
};
