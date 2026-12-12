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
        Schema::table('treatment_events', function (Blueprint $table): void {
            if (! Schema::hasColumn('treatment_events', 'attachment_disk')) {
                $table->string('attachment_disk', 32)->nullable()->after('attachment_path');
            }
            if (! Schema::hasColumn('treatment_events', 'attachment_sha256')) {
                $table->string('attachment_sha256', 64)->nullable()->after('attachment_disk');
            }
            if (! Schema::hasColumn('treatment_events', 'attachment_migrated_at')) {
                $table->timestamp('attachment_migrated_at')->nullable()->after('attachment_sha256');
            }

            $table->index('attachment_disk', 'idx_treatment_events_attachment_disk');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('treatment_events', function (Blueprint $table): void {
            $table->dropIndex('idx_treatment_events_attachment_disk');

            $columnsToDrop = array_values(array_filter(
                ['attachment_migrated_at', 'attachment_sha256', 'attachment_disk'],
                static fn (string $column): bool => Schema::hasColumn('treatment_events', $column)
            ));

            if ($columnsToDrop !== []) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }
};
