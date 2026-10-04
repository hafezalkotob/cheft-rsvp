<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rsvp_events', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('venue');
            $t->text('description')->nullable();
            $t->string('timezone', 64)->default('Asia/Tehran');
            $t->string('status', 20)->default('draft')->index();
            $t->unsignedSmallInteger('max_companions')->default(0);
            $t->unsignedSmallInteger('early_minutes')->default(30);
            $t->unsignedSmallInteger('late_minutes')->default(15);
            $t->timestamp('response_deadline')->nullable();
            $t->timestamp('change_deadline')->nullable();
            $t->timestamps();
        });
        Schema::create('rsvp_slots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('rsvp_events')->restrictOnDelete();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->unsignedInteger('capacity');
            $t->unsignedInteger('reserved')->default(0);
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->index(['event_id', 'starts_at']);
        });
        Schema::create('rsvp_invitations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('rsvp_events')->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('mobile', 20);
            $t->string('guest_name');
            $t->string('token', 64)->unique();
            $t->string('card_token', 64)->unique();
            $t->string('code', 16)->unique();
            $t->string('response', 20)->default('pending')->index();
            $t->foreignId('slot_id')->nullable()->constrained('rsvp_slots')->restrictOnDelete();
            $t->unsignedSmallInteger('companions')->default(0);
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->unique(['event_id', 'user_id']);
        });
        Schema::create('rsvp_challenges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('invitation_id')->constrained('rsvp_invitations')->cascadeOnDelete();
            $t->string('purpose', 20);
            $t->char('session_hash', 64);
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('code_hash');
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamps();
            $t->index('expires_at');
        });
        Schema::create('rsvp_checkins', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invitation_id')->unique()->constrained('rsvp_invitations')->restrictOnDelete();
            $t->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('slot_id')->nullable()->constrained('rsvp_slots')->restrictOnDelete();
            $t->unsignedSmallInteger('companions');
            $t->timestamp('arrived_at');
            $t->string('timing', 24);
            $t->boolean('exception')->default(false);
            $t->text('reason')->nullable();
            $t->timestamps();
        });
        Schema::create('rsvp_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invitation_id')->constrained('rsvp_invitations')->cascadeOnDelete();
            $t->string('kind', 30);
            $t->string('status', 20)->default('queued')->index();
            $t->timestamp('sent_at')->nullable();
            $t->string('error', 255)->nullable();
            $t->timestamps();
        });
        Schema::create('rsvp_audits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invitation_id')->constrained('rsvp_invitations')->cascadeOnDelete();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('action', 40);
            $t->json('data')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['rsvp_audits', 'rsvp_messages', 'rsvp_checkins', 'rsvp_challenges', 'rsvp_invitations', 'rsvp_slots', 'rsvp_events'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
