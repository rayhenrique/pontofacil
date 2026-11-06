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
        Schema::create('sector_managers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sector_id')->constrained('sectors')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['sector_id', 'user_id']);
        });

        if (Schema::hasTable('sectors') && Schema::hasColumn('sectors', 'manager_id')) {
            $now = now();

            $legacyBindings = DB::table('sectors')
                ->whereNotNull('manager_id')
                ->whereExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('users')
                        ->whereColumn('users.id', 'sectors.manager_id');
                })
                ->select(['id as sector_id', 'manager_id as user_id'])
                ->get();

            $rows = [];
            foreach ($legacyBindings as $binding) {
                $rows[] = [
                    'sector_id' => (int) $binding->sector_id,
                    'user_id' => (int) $binding->user_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($rows !== []) {
                DB::table('sector_managers')->insertOrIgnore($rows);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sector_managers');
    }
};
