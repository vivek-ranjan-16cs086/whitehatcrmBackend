<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('leads', 'source_page_name') && ! Schema::hasColumn('leads', 'project_name')) {
            Schema::table('leads', fn (Blueprint $table) => $table->renameColumn('source_page_name', 'project_name'));
        }
        if (Schema::hasColumn('leads', 'project_id')) {
            $foreignKeys = collect(Schema::getForeignKeys('leads'))
                ->filter(fn (array $foreignKey) => in_array('project_id', $foreignKey['columns'] ?? [], true));

            foreach ($foreignKeys as $foreignKey) {
                Schema::table('leads', fn (Blueprint $table) => $table->dropForeign($foreignKey['name'] ?? $foreignKey['columns']));
            }

            Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('project_id'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('leads', 'project_name')) {
            Schema::table('leads', fn (Blueprint $table) => $table->renameColumn('project_name', 'source_page_name'));
        }
    }
};
