<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $status = "'active','not_connected','follow_up','visit','deactive','follow_up_expired','follow_up_complete','booked'";
        $reasons = "'Plot or Villa','Budget','Location','Ready To Move','Rent','Invalid Mobile Number','Others','Switch Off','Fake lead','Not looking for Property','General Enqury'";

        DB::table('leads')->where('status', 'in_process')->update(['status' => 'active']);
        // The test database is SQLite, which has no MODIFY or ENUM.
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement("ALTER TABLE leads MODIFY status ENUM($status) NOT NULL DEFAULT 'active'");
        DB::statement("ALTER TABLE leads MODIFY deactivate_reason ENUM($reasons) NULL");
    }

    public function down(): void
    {
        // Preserve data-safe forward migration; the removed status may have been normalized.
    }
};
