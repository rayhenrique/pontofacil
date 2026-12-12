<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('clinical_access_grants', function (Blueprint $table): void {
            if (! Schema::hasColumn('clinical_access_grants', 'grant_channel')) {
                $table->string('grant_channel', 32)->default('web')->after('grant_reason');
            }
            if (! Schema::hasColumn('clinical_access_grants', 'cli_operator')) {
                $table->string('cli_operator', 120)->nullable()->after('grant_channel');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('clinical_access_grants', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['cli_operator', 'grant_channel'],
                static fn (string $column): bool => Schema::hasColumn('clinical_access_grants', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
