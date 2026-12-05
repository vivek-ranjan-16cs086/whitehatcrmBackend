<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('leads', 'lead_source')) {
            return;
        }

        DB::table('leads')
            ->where(fn ($query) => $query->whereNull('source_website')
                ->orWhereRaw("LOWER(TRIM(source_website)) IN ('', 'manual')"))
            ->whereNotNull('lead_source')
            ->whereRaw("TRIM(lead_source) <> ''")
            ->update(['source_website' => DB::raw('lead_source')]);

        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('lead_source'));
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->string('lead_source')->nullable());
    }
};
