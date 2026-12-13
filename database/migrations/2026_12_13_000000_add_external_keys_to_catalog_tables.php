<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            if (! Schema::hasColumn('brands', 'external_brand_id')) {
                $table->unsignedBigInteger('external_brand_id')
                    ->nullable()
                    ->unique('brands_external_brand_id_unique')
                    ->after('id');
            }
        });

        Schema::table('vehicles', function (Blueprint $table): void {
            if (! Schema::hasColumn('vehicles', 'external_vehicle_key')) {
                $table->string('external_vehicle_key', 191)
                    ->nullable()
                    ->unique('vehicles_external_vehicle_key_unique')
                    ->after('brand_id');
            }
        });

        Schema::table('trims', function (Blueprint $table): void {
            if (! Schema::hasColumn('trims', 'external_trim_key')) {
                $table->string('external_trim_key', 191)
                    ->nullable()
                    ->unique('trims_external_trim_key_unique')
                    ->after('legacy_car_id');
            }

            if (! Schema::hasColumn('trims', 'last_synced_at')) {
                $table->timestamp('last_synced_at')
                    ->nullable()
                    ->after('active');
            }
        });
    }

    public function down(): void
    {
        Schema::table('trims', function (Blueprint $table): void {
            if (Schema::hasColumn('trims', 'external_trim_key')) {
                $table->dropUnique('trims_external_trim_key_unique');
                $table->dropColumn('external_trim_key');
            }

            if (Schema::hasColumn('trims', 'last_synced_at')) {
                $table->dropColumn('last_synced_at');
            }
        });

        Schema::table('vehicles', function (Blueprint $table): void {
            if (Schema::hasColumn('vehicles', 'external_vehicle_key')) {
                $table->dropUnique('vehicles_external_vehicle_key_unique');
                $table->dropColumn('external_vehicle_key');
            }
        });

        Schema::table('brands', function (Blueprint $table): void {
            if (Schema::hasColumn('brands', 'external_brand_id')) {
                $table->dropUnique('brands_external_brand_id_unique');
                $table->dropColumn('external_brand_id');
            }
        });
    }
};
