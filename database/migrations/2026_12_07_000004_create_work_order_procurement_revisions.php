<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_workflows', function (Blueprint $table): void {
            $table->boolean('material_procurement_v4')->default(false);
            $table->foreignId('purchase_supervisor_title_id')->nullable()->constrained('work_order_job_titles')->restrictOnDelete();
            $table->foreignId('purchase_manager_title_id')->nullable()->constrained('work_order_job_titles')->restrictOnDelete();
        });

        Schema::table('tickets', function (Blueprint $table): void {
            $table->foreignId('procurement_workflow_id')->nullable()->constrained('work_order_workflows')->restrictOnDelete();
            $table->foreignId('no_material_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('no_material_at')->nullable();
        });

        Schema::table('work_order_material_lines', fn (Blueprint $table) => $table->string('stock_source', 200)->nullable());
        Schema::table('work_order_material_orders', function (Blueprint $table): void {
            $table->decimal('requested_quantity', 14, 3)->nullable();
            $table->uuid('submission_key')->nullable();
            $table->unique(['work_order_material_line_id', 'submission_key'], 'wo_material_order_submission_unique');
        });

        Schema::create('work_order_procurement_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('work_order_material_orders')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('material_name', 200);
            $table->string('unit', 25);
            $table->decimal('quantity', 14, 3);
            $table->text('specification');
            $table->decimal('estimate_idr', 14, 0);
            $table->string('budget_reference', 200);
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at');
            $table->unique(['order_id', 'version']);
        });

        Schema::create('work_order_procurement_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('revision_id')->constrained('work_order_procurement_revisions')->restrictOnDelete();
            $table->string('stage', 16);
            $table->string('decision', 16);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('job_title_id')->constrained('work_order_job_titles')->restrictOnDelete();
            $table->timestamp('decided_at');
            $table->text('reason');
            $table->unique(['revision_id', 'stage']);
        });
    }

    public function down(): void
    {
        if (DB::table('work_order_workflows')->where('material_procurement_v4', true)
            ->orWhereNotNull('purchase_supervisor_title_id')->orWhereNotNull('purchase_manager_title_id')->exists()
            || DB::table('tickets')->whereNotNull('procurement_workflow_id')->orWhereNotNull('no_material_at')->exists()
            || DB::table('work_order_material_lines')->whereNotNull('stock_source')->exists()
            || DB::table('work_order_material_orders')->whereNotNull('requested_quantity')->exists()
            || DB::table('work_order_procurement_revisions')->exists()
            || DB::table('work_order_procurement_decisions')->exists()) {
            throw new RuntimeException('Konfigurasi atau histori pengadaan V4 sudah tercatat. Gunakan migrasi lanjutan atau restore konsisten.');
        }

        Schema::dropIfExists('work_order_procurement_decisions');
        Schema::dropIfExists('work_order_procurement_revisions');
        Schema::table('work_order_material_orders', function (Blueprint $table): void {
            $table->dropUnique('wo_material_order_submission_unique');
            $table->dropColumn(['requested_quantity', 'submission_key']);
        });
        Schema::table('work_order_material_lines', fn (Blueprint $table) => $table->dropColumn('stock_source'));
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('procurement_workflow_id');
            $table->dropConstrainedForeignId('no_material_by');
            $table->dropColumn('no_material_at');
        });
        Schema::table('work_order_workflows', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('purchase_supervisor_title_id');
            $table->dropConstrainedForeignId('purchase_manager_title_id');
            $table->dropColumn('material_procurement_v4');
        });
    }
};
