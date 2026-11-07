<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rsvp_slots', function (Blueprint $table): void {
            $table->boolean('is_vip')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('rsvp_slots', function (Blueprint $table): void {
            $table->dropColumn('is_vip');
        });
    }
};
