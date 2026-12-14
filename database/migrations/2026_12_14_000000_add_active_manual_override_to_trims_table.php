<?php

use App\Models\Trim;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('trims', 'active_manual_override')) {
            Schema::table('trims', function (Blueprint $table): void {
                $table->boolean('active_manual_override')->default(false)->after('active');
            });
        }

        // Backfill existing non-overridden trims: active = hasSpecs()
        $affectedVehicleIds = [];

        DB::table('trims')
            ->whereNull('deleted_at')
            ->where('active_manual_override', false)
            ->orderBy('id')
            ->chunkById(200, function ($trims) use (&$affectedVehicleIds): void {
                $activateIds = [];
                $deactivateIds = [];

                foreach ($trims as $row) {
                    $specs = is_string($row->specs) ? json_decode($row->specs, true) : $row->specs;
                    $desiredActive = Trim::specsNotEmpty($specs);
                    $currentActive = (bool) $row->active;

                    if ($currentActive !== $desiredActive) {
                        if ($desiredActive) {
                            $activateIds[] = (int) $row->id;
                        } else {
                            $deactivateIds[] = (int) $row->id;
                        }
                        if ($row->vehicle_id !== null) {
                            $affectedVehicleIds[(int) $row->vehicle_id] = true;
                        }
                    }
                }

                if (! empty($activateIds)) {
                    DB::table('trims')->whereIn('id', $activateIds)->update(['active' => true]);
                }
                if (! empty($deactivateIds)) {
                    DB::table('trims')->whereIn('id', $deactivateIds)->update(['active' => false]);
                }
            });

        // Recompute vehicles.starting_price_egp for any vehicles whose trim active status changed
        foreach (array_keys($affectedVehicleIds) as $vehicleId) {
            $minPrice = (int) (DB::table('trims')
                ->whereNull('deleted_at')
                ->where('vehicle_id', $vehicleId)
                ->where('active', true)
                ->where('is_on_hold', false)
                ->where('price_egp', '>', 0)
                ->min('price_egp') ?? 0);

            DB::table('vehicles')
                ->where('id', $vehicleId)
                ->update(['starting_price_egp' => $minPrice]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('trims', 'active_manual_override')) {
            Schema::table('trims', function (Blueprint $table): void {
                $table->dropColumn('active_manual_override');
            });
        }
    }
};
