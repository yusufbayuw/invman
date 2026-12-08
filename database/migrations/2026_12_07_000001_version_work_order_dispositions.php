<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_handling_plans', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(1);
        });
        Schema::table('work_order_revisions', function (Blueprint $table): void {
            $table->string('target', 24)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('work_order_revisions')->whereNotNull('target')->exists()
            || DB::table('work_order_handling_plans')->where('version', '>', 1)->exists()) {
            throw new RuntimeException('Versi rencana sudah digunakan. Pulihkan dengan migrasi lanjutan atau restore konsisten.');
        }
        Schema::table('work_order_revisions', fn (Blueprint $table) => $table->dropColumn('target'));
        Schema::table('work_order_handling_plans', fn (Blueprint $table) => $table->dropColumn('version'));
    }
};
