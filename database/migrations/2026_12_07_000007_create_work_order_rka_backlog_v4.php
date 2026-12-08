<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_workflows', fn (Blueprint $table) => $table->boolean('budget_backlog_v4')->default(false));
        Schema::create('work_order_budget_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->string('source_key', 64);
            $table->unsignedInteger('version');
            $table->unsignedSmallInteger('budget_year');
            $table->string('availability', 16);
            $table->unsignedBigInteger('estimate_idr')->nullable();
            $table->unsignedBigInteger('available_idr')->nullable();
            $table->string('reference', 255)->nullable();
            $table->text('notes');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('checked_at');
            $table->unique(['ticket_id', 'source_key', 'version'], 'wo_budget_review_source_version_unique');
        });
        Schema::create('work_order_backlogs', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->string('source_key', 64);
            $table->string('source_kind', 16);
            $table->string('source_reason', 32);
            $table->unsignedInteger('source_version');
            $table->json('ticket_snapshot');
            $table->foreignId('budget_review_id')->constrained('work_order_budget_reviews')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedSmallInteger('target_year');
            $table->string('risk', 16);
            $table->text('recommendation');
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->date('due_on');
            $table->string('status', 24);
            $table->string('external_reference', 255)->nullable();
            $table->string('resolution_reference', 255)->nullable();
            $table->timestamps();
            $table->unique(['ticket_id', 'source_key'], 'wo_backlog_source_unique');
            $table->index(['target_year', 'status', 'due_on']);
        });
        Schema::create('work_order_backlog_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('backlog_id')->constrained('work_order_backlogs')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('action', 32);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('notes');
            $table->json('before')->nullable();
            $table->json('after');
            $table->timestamp('recorded_at');
            $table->unique(['backlog_id', 'version'], 'wo_backlog_event_version_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('work_order_workflows')->where('budget_backlog_v4', true)->exists()
            || DB::table('work_order_budget_reviews')->exists()
            || DB::table('work_order_backlogs')->exists()
            || DB::table('work_order_backlog_events')->exists()) {
            throw new RuntimeException('Histori anggaran dan tindak lanjut RKA sudah tercatat; gunakan migrasi lanjutan.');
        }
        Schema::dropIfExists('work_order_backlog_events');
        Schema::dropIfExists('work_order_backlogs');
        Schema::dropIfExists('work_order_budget_reviews');
        Schema::table('work_order_workflows', fn (Blueprint $table) => $table->dropColumn('budget_backlog_v4'));
    }
};
