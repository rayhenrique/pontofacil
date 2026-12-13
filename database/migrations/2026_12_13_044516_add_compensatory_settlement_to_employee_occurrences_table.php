<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_occurrences', function (Blueprint $table) {
            $table->foreignUlid('work_time_settlement_id')
                ->nullable()
                ->after('replaces_occurrence_id')
                ->constrained('work_time_settlements')
                ->restrictOnDelete();
            $table->unsignedInteger('compensated_minutes')
                ->nullable()
                ->after('days_count');
            $table->index(['work_time_settlement_id', 'status'], 'occ_settlement_status');
        });
    }

    public function down(): void
    {
        if (DB::table('employee_occurrences')->exists()
            || DB::table('closed_period_employee_snapshots')->whereNotNull('occurrence_snapshot')->exists()) {
            throw new RuntimeException('Rollback bloqueado para preservar ocorrências e quitações.');
        }

        Schema::table('employee_occurrences', function (Blueprint $table) {
            $table->dropForeign(['work_time_settlement_id']);
            $table->dropIndex('occ_settlement_status');
            $table->dropColumn(['work_time_settlement_id', 'compensated_minutes']);
        });
    }
};
