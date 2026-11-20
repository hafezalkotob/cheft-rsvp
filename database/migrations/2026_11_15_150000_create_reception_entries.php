<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rsvp_reception_entries', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('event_id')->constrained('rsvp_events')->restrictOnDelete();
            $t->foreignId('guest_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('invitation_id')->nullable()->constrained('rsvp_invitations')->nullOnDelete();
            $t->foreignId('checkin_id')->nullable()->unique()->constrained('rsvp_checkins')->nullOnDelete();
            $t->foreignId('slot_id')->nullable()->constrained('rsvp_slots')->restrictOnDelete();
            $t->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            $t->uuid('request_key')->unique();
            $t->string('kind', 24);
            $t->string('slot_label', 512)->nullable();
            $t->text('guest_name');
            $t->text('mobile');
            $t->text('reason');
            $t->string('blocked_reason', 255)->nullable();
            $t->string('response_at_arrival', 24)->nullable();
            $t->boolean('without_rsvp');
            $t->unsignedSmallInteger('companions');
            $t->timestamp('arrived_at');
            $t->timestamps();
            $t->index(['event_id', 'guest_id', 'id']);
            $t->index(['event_id', 'kind', 'arrived_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rsvp_reception_entries');
    }
};
