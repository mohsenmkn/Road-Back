<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('road_vehicles', function (Blueprint $table) {
            $table->string('rahkaran_equipment_code', 100)->nullable()->after('normalized_plate');
        });

        DB::table('road_vehicles')
            ->where('vehicle_code', 508)
            ->update(['rahkaran_equipment_code' => '022341']);
    }

    public function down(): void
    {
        Schema::table('road_vehicles', function (Blueprint $table) {
            $table->dropColumn('rahkaran_equipment_code');
        });
    }
};
