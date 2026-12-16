<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('lead_timeline_events', 'lead_response_id')) {
            return;
        }

        Schema::table('lead_timeline_events', function (Blueprint $table) {
            $table->foreignId('lead_response_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lead_timeline_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lead_response_id');
        });
    }
};
