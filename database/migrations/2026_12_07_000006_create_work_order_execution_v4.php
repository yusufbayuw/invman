<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_workflows', fn (Blueprint $table) => $table->boolean('execution_qc_v4')->default(false));
        Schema::table('ticket_maintenance_cases', fn (Blueprint $table) => $table->timestamp('execution_acknowledged_at')->nullable());
        Schema::create('work_order_execution_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at');
            $table->text('diagnosis');
            $table->text('actions');
            $table->string('outcome', 16);
            $table->json('material_snapshot');
            $table->foreignUuid('evidence_comment_id')->constrained('ticket_comments')->restrictOnDelete();
            $table->json('evidence');
            $table->unique(['ticket_id', 'version']);
        });
        Schema::create('work_order_execution_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('result_id')->constrained('work_order_execution_results')->restrictOnDelete();
            $table->string('stage', 16);
            $table->string('decision', 16);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('job_title_id')->nullable()->constrained('work_order_job_titles')->restrictOnDelete();
            $table->timestamp('decided_at');
            $table->text('notes');
            $table->unique(['result_id', 'stage']);
            $table->unique(['result_id', 'actor_id']);
        });
        Schema::create('work_order_execution_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->unsignedInteger('attempt');
            $table->unsignedTinyInteger('percent');
            $table->text('notes');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->uuid('submission_key');
            $table->unique(['ticket_id', 'submission_key'], 'wo_execution_progress_submission_unique');
            $table->index(['ticket_id', 'attempt']);
        });
        Schema::create('work_order_material_dispositions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('line_id')->constrained('work_order_material_lines')->restrictOnDelete();
            $table->unsignedInteger('attempt');
            $table->string('kind', 12);
            $table->decimal('quantity', 14, 3);
            $table->string('status', 16);
            $table->text('notes');
            $table->string('destination', 200)->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_notes')->nullable();
            $table->uuid('submission_key');
            $table->unique(['line_id', 'submission_key'], 'wo_material_disposition_submission_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('work_order_workflows')->where('execution_qc_v4', true)->exists()
            || DB::table('ticket_maintenance_cases')->whereNotNull('execution_acknowledged_at')->exists()
            || DB::table('work_order_execution_results')->exists()
            || DB::table('work_order_execution_decisions')->exists()
            || DB::table('work_order_execution_progress')->exists()
            || DB::table('work_order_material_dispositions')->exists()) {
            throw new RuntimeException('Histori pelaksanaan V4 sudah tercatat; gunakan migrasi lanjutan.');
        }
        Schema::dropIfExists('work_order_material_dispositions');
        Schema::dropIfExists('work_order_execution_progress');
        Schema::dropIfExists('work_order_execution_decisions');
        Schema::dropIfExists('work_order_execution_results');
        Schema::table('ticket_maintenance_cases', fn (Blueprint $table) => $table->dropColumn('execution_acknowledged_at'));
        Schema::table('work_order_workflows', fn (Blueprint $table) => $table->dropColumn('execution_qc_v4'));
    }
};
