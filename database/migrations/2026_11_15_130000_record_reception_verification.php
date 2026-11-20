<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rsvp_challenges', function (Blueprint $table) {
            $table->string('sms_status', 24)->nullable();
            $table->string('verification_method', 24)->nullable();
        });
        Schema::table('rsvp_checkins', function (Blueprint $table) {
            // Null means the historical record did not capture this fact.
            $table->string('verification_method', 24)->nullable()->index();
            $table->timestamp('verified_at')->nullable();
            $table->boolean('without_rsvp')->nullable()->index();
            $table->string('response_at_arrival', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rsvp_checkins', function (Blueprint $table) {
            $table->dropIndex(['verification_method']);
            $table->dropIndex(['without_rsvp']);
            $table->dropColumn(['verification_method', 'verified_at', 'without_rsvp', 'response_at_arrival']);
        });
        Schema::table('rsvp_challenges', fn (Blueprint $table) => $table->dropColumn(['sms_status', 'verification_method']));
    }
};
