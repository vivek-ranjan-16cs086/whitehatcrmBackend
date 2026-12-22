<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('team_user')->groupBy('user_id')->havingRaw('COUNT(*) > 1')->pluck('user_id');
        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('Choose one team before migrating for user IDs '.$duplicates->implode(', '));
        }
        Schema::table('team_user', fn (Blueprint $table) => $table->unique('user_id'));
        Schema::create('project_team', function (Blueprint $table) {
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->primary(['team_id', 'project_id']);
        });
        Schema::create('team_member_projects', function (Blueprint $table) {
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('project_id');
            $table->primary(['team_id', 'user_id', 'project_id']);
            $table->foreign(['team_id', 'user_id'])->references(['team_id', 'user_id'])->on('team_user')->cascadeOnDelete();
            $table->foreign(['team_id', 'project_id'])->references(['team_id', 'project_id'])->on('project_team')->cascadeOnDelete();
        });
        DB::table('project_team')->insertUsing(['team_id', 'project_id'],
            DB::table('teams')->whereNotNull('project_id')->select('id', 'project_id'));
        DB::table('team_member_projects')->insertUsing(['team_id', 'user_id', 'project_id'],
            DB::table('team_user as m')->join('project_team as p', 'p.team_id', '=', 'm.team_id')
                ->select('m.team_id', 'm.user_id', 'p.project_id'));
    }

    public function down(): void
    {
        Schema::dropIfExists('team_member_projects');
        Schema::dropIfExists('project_team');
        Schema::table('team_user', fn (Blueprint $table) => $table->dropUnique(['user_id']));
    }
};
