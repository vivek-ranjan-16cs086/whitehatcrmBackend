<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema;
use Illuminate\Support\Facades\Schema as SchemaFacade;

return new class extends Migration
{
    public function up(): void
    {
        if (!SchemaFacade::hasColumn('users', 'last_seen_at')) {
            SchemaFacade::table('users', fn (Schema\Blueprint $table) => $table->timestamp('last_seen_at')->nullable());
        }
    }

    public function down(): void
    {
        SchemaFacade::table('users', fn (Schema\Blueprint $table) => $table->dropColumn('last_seen_at'));
    }
};
