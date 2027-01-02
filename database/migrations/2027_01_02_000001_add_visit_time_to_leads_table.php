<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('leads', 'visit_reminded_at')) {
            return;
        }

        Schema::table('leads', function (Blueprint $table) {
            $table->dateTime('visit_date')->nullable()->change();
            $table->timestamp('visit_reminded_at')->nullable()->index();
        });

        // Existing visits only had a date: book them at 10:00 AM.
        $tenAm = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? 'DATE_ADD(DATE(visit_date), INTERVAL 10 HOUR)'
            : "datetime(date(visit_date), '+10 hours')";

        DB::table('leads')->whereNotNull('visit_date')->update(['visit_date' => DB::raw($tenAm)]);
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['visit_reminded_at']);
            $table->dropColumn('visit_reminded_at');
            $table->date('visit_date')->nullable()->change();
        });
    }
};
