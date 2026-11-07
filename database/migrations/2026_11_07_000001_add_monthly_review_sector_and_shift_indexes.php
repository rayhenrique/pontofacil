<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Índices aditivos para otimização da Conferência Mensal por setor,
     * busca nominal e leitura de plantões por intervalo local.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->index(['sector_id', 'id'], 'employees_sector_id_id_idx');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->index(['name'], 'users_name_idx');
        });

        Schema::table('shift_assignments', function (Blueprint $table): void {
            $table->index(
                ['employee_id', 'start_at_local', 'end_at_local'],
                'shift_assignments_emp_local_period_idx'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shift_assignments', function (Blueprint $table): void {
            $table->dropIndex('shift_assignments_emp_local_period_idx');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex('users_name_idx');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropIndex('employees_sector_id_id_idx');
        });
    }
};
