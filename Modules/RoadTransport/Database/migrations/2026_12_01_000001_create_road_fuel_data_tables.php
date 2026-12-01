<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('road_fuel_rates', function (Blueprint $table) {
            $table->id();
            $table->date('from_date');
            $table->date('to_date');
            $table->unsignedBigInteger('rate_per_liter_rials');
            $table->unsignedBigInteger('entered_by')->nullable();
            $table->timestamps();
            $table->index(['from_date', 'to_date']);
        });

        Schema::create('road_fuel_usages', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('vehicle_code');
            $table->date('used_at');
            $table->decimal('liters', 14, 3);
            $table->unsignedBigInteger('entered_by')->nullable();
            $table->timestamps();
            $table->unique(['vehicle_code', 'used_at']);
            $table->index('used_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('road_fuel_usages');
        Schema::dropIfExists('road_fuel_rates');
    }
};
