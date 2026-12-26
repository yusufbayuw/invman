<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_categories', function (Blueprint $table): void {
            $table->foreignId('default_management_id')->nullable()
                ->constrained('g002_m003_item_management')->restrictOnDelete();
        });
        Schema::table('work_order_workflows', function (Blueprint $table): void {
            $table->foreignId('g002_m003_item_management_id')->nullable()
                ->constrained('g002_m003_item_management')->restrictOnDelete();
            $table->index(['g002_m003_item_management_id', 'g001_m001_unit_id', 'status', 'version'], 'wo_group_unit_version');
        });
        Schema::table('tickets', fn (Blueprint $table) => $table->boolean('handling_scoped')->default(false));
    }

    public function down(): void
    {
        // Removing routing enforcement on already-routed tickets would expand access.
        if (\Illuminate\Support\Facades\DB::table('tickets')->where('handling_scoped', true)->exists()
            || \Illuminate\Support\Facades\DB::table('work_order_workflows')->whereNotNull('g002_m003_item_management_id')->exists()) {
            throw new RuntimeException('Routing pengelola sudah digunakan. Pulihkan melalui migrasi lanjutan atau restore konsisten.');
        }
        Schema::table('tickets', fn (Blueprint $table) => $table->dropColumn('handling_scoped'));
        Schema::table('work_order_workflows', function (Blueprint $table): void {
            $table->dropIndex('wo_group_unit_version');
            $table->dropConstrainedForeignId('g002_m003_item_management_id');
        });
        Schema::table('ticket_categories', fn (Blueprint $table) => $table->dropConstrainedForeignId('default_management_id'));
    }
};
