<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rsvp_companions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invitation_id')->constrained('rsvp_invitations')->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('phone', 32);
            $table->timestamps();
            $table->unique(['invitation_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rsvp_companions');
    }
};
