<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Trim;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CatalogYearWindowPruner
{
    /**
     * Compute the inclusive [minYear, maxYear] rolling window based on now()->year.
     *
     * @return array{min: int, current: int, max: int}
     */
    public static function window(): array
    {
        $current = (int) now()->year;
        $pastOffset = max(0, (int) config('services.catalog_sync.year_window_past', 1));
        $futureOffset = max(0, (int) config('services.catalog_sync.year_window_future', 1));

        return [
            'min' => $current - $pastOffset,
            'current' => $current,
            'max' => $current + $futureOffset,
        ];
    }

    /**
     * Purge vehicles (and their trims) whose model year falls outside [$minYear, $maxYear].
     *
     * - Vehicles with zero booking-referenced trims are force-deleted after cleaning up
     *   favorites, compare_items, suggested_comparison_trim_id, and curated AppSettings.
     * - Trims referenced by historical bookings are deactivated + soft-deleted (along with
     *   their parent vehicle) and logged with a warning so booking FKs are never broken.
     *
     * @return array{
     *     purged_vehicles: int,
     *     purged_trims: int,
     *     soft_deleted_vehicles: int,
     *     soft_deleted_trims: int
     * }
     */
    public static function prune(int $minYear, ?int $maxYear = null): array
    {
        $stats = [
            'purged_vehicles' => 0,
            'purged_trims' => 0,
            'soft_deleted_vehicles' => 0,
            'soft_deleted_trims' => 0,
        ];

        $outOfWindowVehicles = Vehicle::withTrashed()
            ->where(function ($query) use ($minYear, $maxYear): void {
                $query->where('year', '<', $minYear);
                if ($maxYear !== null) {
                    $query->orWhere('year', '>', $maxYear);
                }
            })
            ->get();

        if ($outOfWindowVehicles->isEmpty()) {
            return $stats;
        }

        $removedTrimIds = [];
        $removedVehicleIds = [];

        DB::transaction(function () use ($outOfWindowVehicles, &$stats, &$removedTrimIds, &$removedVehicleIds): void {
            foreach ($outOfWindowVehicles as $vehicle) {
                $trimIds = Trim::withTrashed()
                    ->where('vehicle_id', $vehicle->id)
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                $bookedTrimIds = ! empty($trimIds)
                    ? DB::table('bookings')
                        ->whereIn('trim_id', $trimIds)
                        ->distinct()
                        ->pluck('trim_id')
                        ->map(static fn ($id): int => (int) $id)
                        ->all()
                    : [];

                if (! empty($trimIds)) {
                    DB::table('favorites')->whereIn('trim_id', $trimIds)->delete();
                    DB::table('compare_items')->whereIn('trim_id', $trimIds)->delete();
                    DB::table('trims')
                        ->whereIn('suggested_comparison_trim_id', $trimIds)
                        ->update(['suggested_comparison_trim_id' => null]);
                    $removedTrimIds = array_merge($removedTrimIds, $trimIds);
                }

                $removedVehicleIds[] = (int) $vehicle->id;

                if (empty($bookedTrimIds)) {
                    if (! empty($trimIds)) {
                        Trim::withTrashed()->whereIn('id', $trimIds)->forceDelete();
                        $stats['purged_trims'] += count($trimIds);
                    }

                    $vehicle->forceDelete();
                    $stats['purged_vehicles']++;

                    continue;
                }

                // Some trims on this vehicle are referenced by historical bookings:
                // force-delete unbooked trims, and deactivate + soft-delete booked trims & vehicle.
                $unbookedTrimIds = array_values(array_diff($trimIds, $bookedTrimIds));
                if (! empty($unbookedTrimIds)) {
                    Trim::withTrashed()->whereIn('id', $unbookedTrimIds)->forceDelete();
                    $stats['purged_trims'] += count($unbookedTrimIds);
                }

                $now = now();
                $bookedTrims = Trim::withTrashed()->whereIn('id', $bookedTrimIds)->get();
                foreach ($bookedTrims as $bookedTrim) {
                    $wasAlreadyInactiveAndTrashed = ! $bookedTrim->active && $bookedTrim->trashed();
                    $bookedTrim->active = false;
                    if (! $bookedTrim->trashed()) {
                        $bookedTrim->deleted_at = $now;
                    }
                    $bookedTrim->saveQuietly();

                    if (! $wasAlreadyInactiveAndTrashed) {
                        $stats['soft_deleted_trims']++;
                    }
                }

                $vehicleAlreadyInactiveAndTrashed = ! $vehicle->active && $vehicle->trashed();
                $vehicle->active = false;
                $vehicle->starting_price_egp = 0;
                if (! $vehicle->trashed()) {
                    $vehicle->deleted_at = $now;
                }
                $vehicle->saveQuietly();

                if (! $vehicleAlreadyInactiveAndTrashed) {
                    $stats['soft_deleted_vehicles']++;
                }

                Log::warning('Out-of-window vehicle has trims referenced by bookings; deactivated and soft-deleted instead of force-deleting.', [
                    'vehicle_id' => $vehicle->id,
                    'model' => $vehicle->model,
                    'year' => $vehicle->year,
                    'booked_trim_ids' => $bookedTrimIds,
                ]);
            }

            self::pruneAppSettings($removedVehicleIds, $removedTrimIds);
        }, 3);

        return $stats;
    }

    /**
     * @param  list<int>  $removedVehicleIds
     * @param  list<int>  $removedTrimIds
     */
    private static function pruneAppSettings(array $removedVehicleIds, array $removedTrimIds): void
    {
        if (! empty($removedVehicleIds)) {
            $heroIds = AppSetting::get('home_hero_vehicle_ids');
            if (is_array($heroIds) && ! empty($heroIds)) {
                $filtered = array_values(array_filter(
                    $heroIds,
                    static fn ($id): bool => ! in_array((int) $id, $removedVehicleIds, true),
                ));
                if ($filtered !== $heroIds) {
                    AppSetting::put('home_hero_vehicle_ids', $filtered);
                }
            }
        }

        if (! empty($removedTrimIds)) {
            $budgetIds = AppSetting::get('budget_pick_trim_ids');
            if (is_array($budgetIds) && ! empty($budgetIds)) {
                $filtered = array_values(array_filter(
                    $budgetIds,
                    static fn ($id): bool => ! in_array((int) $id, $removedTrimIds, true),
                ));
                if ($filtered !== $budgetIds) {
                    AppSetting::put('budget_pick_trim_ids', $filtered);
                }
            }

            $smartMatches = AppSetting::get('smart_matches');
            if (is_array($smartMatches) && ! empty($smartMatches)) {
                $filtered = array_values(array_filter(
                    $smartMatches,
                    static fn ($row): bool => ! is_array($row) || ! in_array((int) ($row['trim_id'] ?? 0), $removedTrimIds, true),
                ));
                if ($filtered !== $smartMatches) {
                    AppSetting::put('smart_matches', $filtered);
                }
            }
        }
    }
}
