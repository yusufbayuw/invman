<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_order_consultations', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('ticket_id')->constrained('work_order_intakes', 'ticket_id')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('g001_m001_units')->restrictOnDelete();
            $table->foreignId('management_id')->constrained('g002_m003_item_management')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('participant_id')->constrained('users', indexName: 'wo_consultations_participant_fk')->restrictOnDelete();
            $table->text('question');
            $table->dateTime('due_at');
            $table->string('status', 16)->default('pending');
            $table->text('answer')->nullable();
            $table->text('evidence_reference')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('withdrawal_reason')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
            $table->index(['ticket_id', 'participant_id', 'status'], 'wo_consultations_ticket_participant_status');
        });
    }

    public function down(): void
    {
        if (DB::table('work_order_consultations')->exists()) {
            throw new RuntimeException('Konsultasi sudah digunakan. Pulihkan dengan migrasi lanjutan atau restore konsisten.');
        }
        Schema::dropIfExists('work_order_consultations');
    }
};
