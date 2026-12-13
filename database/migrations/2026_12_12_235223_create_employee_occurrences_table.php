<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_occurrences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('category', 40);
            $table->string('subtype', 40);
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('version');
            $table->date('start_date');
            $table->date('end_date');
            $table->dateTime('starts_at_local');
            $table->dateTime('ends_at_local');
            $table->string('timezone', 64);
            $table->unsignedInteger('days_count');
            $table->string('work_impact_mode', 32)->nullable();
            $table->string('public_summary');
            $table->boolean('has_sensitive_medical_data');
            $table->text('administrative_act_ref')->nullable();
            $table->text('reason_text');
            $table->text('attachment_path')->nullable();
            $table->text('attachment_sha256')->nullable();
            $table->json('warnings');
            $table->foreignUlid('replaces_occurrence_id')->nullable()->unique()->constrained('employee_occurrences')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            foreach (['edited_by', 'approved_by', 'rejected_by', 'cancelled_by', 'revoked_by'] as $column) {
                $table->foreignId($column)->nullable()->constrained('users')->restrictOnDelete();
            }
            foreach (['edited_at', 'decided_at', 'cancelled_at', 'revoked_at'] as $column) {
                $table->dateTime($column)->nullable();
            }
            $table->timestamps();
            $table->index(['employee_id', 'start_date', 'end_date'], 'occ_employee_dates');
            $table->index(['status', 'start_date', 'end_date'], 'occ_status_dates');
            $table->index(['category', 'status']);
            $table->index(['employee_id', 'status', 'starts_at_local', 'ends_at_local'], 'occ_overlap');
            $table->unique(['id', 'employee_id'], 'occ_identity');
        });

        Schema::create('employee_occurrence_revisions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('employee_occurrence_id');
            $table->unsignedBigInteger('employee_id');
            $table->foreign(['employee_occurrence_id', 'employee_id'], 'rev_owner')
                ->references(['id', 'employee_id'])->on('employee_occurrences')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('action', 16);
            $table->string('status', 20);
            $table->char('idempotency_key', 64);
            $table->char('command_digest', 64);
            $table->mediumText('snapshot');
            $table->dateTime('created_at');
            $table->unique(['employee_id', 'idempotency_key'], 'rev_command');
            $table->unique(['employee_occurrence_id', 'version'], 'rev_version');
        });
    }

    public function down(): void
    {
        if (DB::table('employee_occurrences')->exists() || DB::table('employee_occurrence_revisions')->exists()) {
            throw new RuntimeException('Rollback bloqueado para preservar o histórico de ocorrências.');
        }

        Schema::dropIfExists('employee_occurrence_revisions');
        Schema::dropIfExists('employee_occurrences');
    }
};
