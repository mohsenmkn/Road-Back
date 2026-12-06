<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('road_manual_incomes', function (Blueprint $table) {
            $table->unsignedInteger('personnel_code')->nullable()->after('vehicle_code');
            $table->text('description')->nullable()->after('revenue_rials');
        });
    }

    public function down(): void
    {
        Schema::table('road_manual_incomes', function (Blueprint $table) {
            $table->dropColumn(['personnel_code', 'description']);
        });
    }
};
