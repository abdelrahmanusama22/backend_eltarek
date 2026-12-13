<?php

namespace App\Console\Commands;

use App\Models\Trim;
use App\Models\Vehicle;
use App\Services\CatalogYearWindowPruner;
use App\Support\CatalogEvents;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CleanupOldVehicles extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:cleanup-old-vehicles';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Purge out-of-window legacy vehicles (year < currentYear - pastOffset), zero-price records, and truly orphaned vehicles.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $window = CatalogYearWindowPruner::window();
        $minYear = $window['min'];
        $maxYear = $window['max'];

        $this->info("Starting cleanup of out-of-window vehicles (allowed window: {$minYear}-{$maxYear}), zero-price records, and orphaned vehicles...");

        try {
            CatalogEvents::suppress();
            try {
                // 1. Prune all out-of-window vehicles safely (force-delete unbooked, soft-delete+deactivate booked)
                $pruneStats = CatalogYearWindowPruner::prune($minYear, $maxYear);
                $totalVehiclesDeleted = $pruneStats['purged_vehicles'];
                $totalTrimsDeleted = $pruneStats['purged_trims'];

                if ($pruneStats['purged_vehicles'] > 0 || $pruneStats['purged_trims'] > 0) {
                    $this->info("Purged {$pruneStats['purged_vehicles']} out-of-window vehicles and {$pruneStats['purged_trims']} trims.");
                }
                if ($pruneStats['soft_deleted_vehicles'] > 0 || $pruneStats['soft_deleted_trims'] > 0) {
                    $this->warn("Deactivated & soft-deleted {$pruneStats['soft_deleted_vehicles']} out-of-window vehicles and {$pruneStats['soft_deleted_trims']} trims referenced by bookings.");
                }

                DB::transaction(function () use (&$totalTrimsDeleted, &$totalVehiclesDeleted): void {
                    // 2. Delete zero-price trims not referenced by bookings
                    $zeroPriceTrimIds = Trim::where('price_egp', '<=', 0)->pluck('id')->all();
                    if (! empty($zeroPriceTrimIds)) {
                        $bookedZeroIds = DB::table('bookings')->whereIn('trim_id', $zeroPriceTrimIds)->pluck('trim_id')->all();
                        $deletableZeroIds = array_values(array_diff($zeroPriceTrimIds, $bookedZeroIds));
                        if (! empty($deletableZeroIds)) {
                            DB::table('favorites')->whereIn('trim_id', $deletableZeroIds)->delete();
                            DB::table('compare_items')->whereIn('trim_id', $deletableZeroIds)->delete();
                            DB::table('trims')->whereIn('suggested_comparison_trim_id', $deletableZeroIds)->update(['suggested_comparison_trim_id' => null]);
                            $zeroPriceTrimsDeleted = Trim::whereIn('id', $deletableZeroIds)->forceDelete();
                            $totalTrimsDeleted += $zeroPriceTrimsDeleted;
                            if ($zeroPriceTrimsDeleted > 0) {
                                $this->info("Deleted {$zeroPriceTrimsDeleted} zero-price trims.");
                            }
                        }
                    }

                    // 3. Target truly zero-price vehicles (preserve vehicles that still have priced inactive/trashed trims or bookings)
                    $vehicles = Vehicle::where('starting_price_egp', '<=', 0)
                        ->whereDoesntHave('allTrims', fn ($q) => $q->withTrashed()->where('price_egp', '>', 0))
                        ->get();
                    $vehicleIds = $vehicles->pluck('id')->all();

                    if (! empty($vehicleIds)) {
                        $bookedVehicleIds = Trim::withTrashed()
                            ->whereIn('vehicle_id', $vehicleIds)
                            ->whereIn('id', DB::table('bookings')->select('trim_id'))
                            ->pluck('vehicle_id')
                            ->unique()
                            ->all();
                        $deletableVehicleIds = array_values(array_diff($vehicleIds, $bookedVehicleIds));

                        if (! empty($deletableVehicleIds)) {
                            $trimIds = Trim::withTrashed()->whereIn('vehicle_id', $deletableVehicleIds)->pluck('id')->all();
                            if (! empty($trimIds)) {
                                DB::table('favorites')->whereIn('trim_id', $trimIds)->delete();
                                DB::table('compare_items')->whereIn('trim_id', $trimIds)->delete();
                                DB::table('trims')->whereIn('suggested_comparison_trim_id', $trimIds)->update(['suggested_comparison_trim_id' => null]);
                                $associatedTrimsDeleted = Trim::withTrashed()->whereIn('id', $trimIds)->forceDelete();
                                $totalTrimsDeleted += $associatedTrimsDeleted;
                                if ($associatedTrimsDeleted > 0) {
                                    $this->info("Deleted {$associatedTrimsDeleted} trims associated with zero-price vehicles.");
                                }
                            }

                            $vehiclesDeleted = Vehicle::whereIn('id', $deletableVehicleIds)->forceDelete();
                            $totalVehiclesDeleted += $vehiclesDeleted;
                            if ($vehiclesDeleted > 0) {
                                $this->info("Deleted {$vehiclesDeleted} zero-price vehicles.");
                            }
                        }
                    }

                    // 4. Clean truly orphaned vehicles (0 trims even including inactive/held/soft-deleted trims)
                    $orphanedIds = Vehicle::whereDoesntHave('allTrims', fn ($q) => $q->withTrashed())
                        ->pluck('id')
                        ->all();
                    if (! empty($orphanedIds)) {
                        $orphanedDeleted = Vehicle::whereIn('id', $orphanedIds)->forceDelete();
                        $totalVehiclesDeleted += $orphanedDeleted;
                        if ($orphanedDeleted > 0) {
                            $this->info("Deleted {$orphanedDeleted} orphaned vehicles (0 trims).");
                        }
                    }
                });

                $this->info("Cleanup complete! Total purged: {$totalVehiclesDeleted} vehicles, {$totalTrimsDeleted} trims.");
            } finally {
                CatalogEvents::resume();
            }

            CatalogEvents::broadcast('Catalog cleanup completed');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('An error occurred during cleanup: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
