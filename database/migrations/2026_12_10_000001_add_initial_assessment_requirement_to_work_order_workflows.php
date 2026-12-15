<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_workflows', function (Blueprint $table): void {
            $table->boolean('require_initial_assessment')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('work_order_workflows', function (Blueprint $table): void {
            $table->dropColumn('require_initial_assessment');
        });
    }
};
