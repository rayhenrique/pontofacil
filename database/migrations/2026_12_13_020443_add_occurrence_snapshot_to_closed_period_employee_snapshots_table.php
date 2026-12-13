<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('closed_period_employee_snapshots', function (Blueprint $table) {
            $table->json('occurrence_snapshot')->nullable()->after('treatment_snapshot');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('closed_period_employee_snapshots')->whereNotNull('occurrence_snapshot')->exists()) {
            throw new RuntimeException('Rollback bloqueado para preservar snapshots de ocorrências.');
        }

        Schema::table('closed_period_employee_snapshots', function (Blueprint $table) {
            $table->dropColumn('occurrence_snapshot');
        });
    }
};
