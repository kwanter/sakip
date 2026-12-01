<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds the measurement_type column that the indicator form and
     * PerformanceIndicatorController already write, but that
     * 2025_10_23_add_kegiatan_and_measurement_type_to_performance_indicators
     * never created despite its docblock.
     */
    public function up(): void
    {
        Schema::table('performance_indicators', function (Blueprint $table) {
            if (! Schema::hasColumn('performance_indicators', 'measurement_type')) {
                $table->string('measurement_type', 50)->nullable()->after('measurement_unit');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('performance_indicators', function (Blueprint $table) {
            if (Schema::hasColumn('performance_indicators', 'measurement_type')) {
                $table->dropColumn('measurement_type');
            }
        });
    }
};
