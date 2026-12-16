<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            if (!Schema::hasColumn('projects', 'inventory')) {
                $table->string('inventory')->nullable();
            }
            foreach (['min_price', 'max_price'] as $column) {
                if (!Schema::hasColumn('projects', $column)) {
                    $table->decimal($column, 18, 2)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        // Imported databases may already have these columns and populated project data.
    }
};
