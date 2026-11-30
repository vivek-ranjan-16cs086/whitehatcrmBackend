<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_timeline_events', function (Blueprint $table) {
            $table->json('event_details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lead_timeline_events', function (Blueprint $table) {
            $table->dropColumn('event_details');
        });
    }
};
