<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_order_intakes', function (Blueprint $table): void {
            $table->foreignUuid('ticket_id')->primary()->constrained('tickets')->restrictOnDelete();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at');
        });
        Schema::create('work_order_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('ticket_id')->constrained('work_order_intakes', 'ticket_id')->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('priority', 16);
            $table->text('diagnosis');
            $table->text('observations')->nullable();
            $table->text('estimated_work')->nullable();
            $table->unsignedBigInteger('estimated_cost')->nullable();
            $table->timestamp('recorded_at');
            $table->unique(['ticket_id', 'version']);
        });
    }

    public function down(): void
    {
        if (DB::table('work_order_intakes')->exists()) {
            throw new RuntimeException('Penerimaan Work Order sudah tercatat. Pulihkan dengan migrasi lanjutan atau restore konsisten.');
        }
        Schema::dropIfExists('work_order_assessments');
        Schema::dropIfExists('work_order_intakes');
    }
};
