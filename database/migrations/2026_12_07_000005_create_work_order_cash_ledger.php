<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_workflows', fn (Blueprint $table) => $table->boolean('cash_settlement_v4')->default(false));
        Schema::create('work_order_cash_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('revision_id')->constrained('work_order_procurement_revisions')->restrictOnDelete();
            $table->foreignId('advance_id')->nullable()->constrained('work_order_cash_entries')->restrictOnDelete();
            $table->string('kind', 12);
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('amount');
            $table->decimal('quantity', 14, 3)->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('custodian_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('reference', 200);
            $table->string('vendor', 200)->nullable();
            $table->string('invoice_key', 64)->nullable()->unique();
            $table->string('evidence_path', 255)->nullable();
            $table->string('evidence_sha256', 64)->nullable()->unique();
            $table->text('decision_note')->nullable();
            $table->uuid('submission_key');
            $table->timestamp('recorded_at');
            $table->unique(['revision_id', 'submission_key'], 'wo_cash_revision_submission_unique');
        });
        Schema::create('work_order_cash_completions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('revision_id')->unique()->constrained('work_order_procurement_revisions')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('declared_at');
            $table->text('notes');
        });
    }

    public function down(): void
    {
        if (DB::table('work_order_cash_entries')->exists()
            || DB::table('work_order_cash_completions')->exists()
            || DB::table('work_order_workflows')->where('cash_settlement_v4', true)->exists()) {
            throw new RuntimeException('Histori kas atau konfigurasi sudah tercatat. Gunakan migrasi lanjutan.');
        }
        Schema::dropIfExists('work_order_cash_completions');
        Schema::dropIfExists('work_order_cash_entries');
        Schema::table('work_order_workflows', fn (Blueprint $table) => $table->dropColumn('cash_settlement_v4'));
    }
};
