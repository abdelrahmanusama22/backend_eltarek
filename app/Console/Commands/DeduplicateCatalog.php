<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\Brand;
use App\Models\Trim;
use App\Models\Vehicle;
use App\Support\CatalogEvents;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DeduplicateCatalog extends Command
{
    protected $signature = 'catalog:deduplicate
        {--dry-run : Preview duplicates without modifying the database (default)}
        {--apply : Apply deduplication changes inside a database transaction}';

    protected $description = 'Detect and safely merge duplicate brands, vehicles, and trims while preserving curated fields and foreign key references.';

    public function handle(): int
    {
        if ($this->option('dry-run') && $this->option('apply')) {
            $this->error('Cannot pass both --dry-run and --apply at the same time.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $modeLabel = $apply ? 'APPLY MODE' : 'DRY RUN';
        $this->info("Running catalog deduplication ({$modeLabel})...");

        // 1. Inspect duplicate brands by normalized name
        $brands = Brand::withTrashed()->get();
        $brandGroups = $brands
            ->groupBy(fn (Brand $b): string => Str::lower(Str::squish((string) $b->name)))
            ->filter(fn (Collection $group): bool => $group->count() > 1);

        $brandIdRemap = [];
        foreach ($brandGroups as $group) {
            $sorted = $this->sortBrandsForKeep($group);
            /** @var Brand $keeper */
            $keeper = $sorted->first();
            foreach ($sorted->slice(1) as $loser) {
                $brandIdRemap[$loser->id] = $keeper->id;
            }
        }

        // 2. Inspect duplicate vehicles by canonical (brand, normalized model, year)
        $vehicles = Vehicle::withTrashed()->get();
        $vehicleGroups = $vehicles
            ->groupBy(function (Vehicle $v) use ($brandIdRemap): string {
                $canonicalBrandId = $brandIdRemap[$v->brand_id] ?? $v->brand_id;

                return $canonicalBrandId.'|'.Str::lower(Str::squish((string) $v->model)).'|'.((int) $v->year);
            })
            ->filter(fn (Collection $group): bool => $group->count() > 1);

        $vehicleIdRemap = [];
        foreach ($vehicleGroups as $group) {
            $sorted = $this->sortVehiclesForKeep($group);
            /** @var Vehicle $keeper */
            $keeper = $sorted->first();
            foreach ($sorted->slice(1) as $loser) {
                $vehicleIdRemap[$loser->id] = $keeper->id;
            }
        }

        // 3. Inspect duplicate trims:
        //    Group by canonical (vehicle, normalized trim name) AND merge any groups sharing the same non-empty legacy_car_id.
        $trims = Trim::withTrashed()->with(['vehicle' => fn ($q) => $q->withTrashed()->with(['brand' => fn ($bq) => $bq->withTrashed()])])->get();

        $trimDuplicateGroups = $this->buildTrimDuplicateGroups($trims, $vehicleIdRemap);

        // Collect FK reference counts for reporting
        $bookingCounts = DB::table('bookings')
            ->select('trim_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('trim_id')
            ->pluck('cnt', 'trim_id');
        $favoriteCounts = DB::table('favorites')
            ->select('trim_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('trim_id')
            ->pluck('cnt', 'trim_id');
        $compareCounts = DB::table('compare_items')
            ->select('trim_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('trim_id')
            ->pluck('cnt', 'trim_id');
        $suggestedCounts = DB::table('trims')
            ->whereNotNull('suggested_comparison_trim_id')
            ->select('suggested_comparison_trim_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('suggested_comparison_trim_id')
            ->pluck('cnt', 'suggested_comparison_trim_id');

        $totalBrandsToMerge = count($brandIdRemap);
        $totalVehiclesToMerge = count($vehicleIdRemap);
        $totalTrimsToMerge = 0;
        $totalBookingsToRepoint = 0;
        $totalFavoritesToRepoint = 0;
        $totalCompareToRepoint = 0;
        $totalSuggestedToRepoint = 0;

        $trimPlans = [];
        foreach ($trimDuplicateGroups as $group) {
            $sorted = $this->sortTrimsForKeep($group, $bookingCounts, $favoriteCounts, $compareCounts);
            /** @var Trim $keeper */
            $keeper = $sorted->first();
            $losers = $sorted->slice(1)->values();

            $bookings = $losers->sum(fn (Trim $t): int => (int) ($bookingCounts[$t->id] ?? 0));
            $favorites = $losers->sum(fn (Trim $t): int => (int) ($favoriteCounts[$t->id] ?? 0));
            $compares = $losers->sum(fn (Trim $t): int => (int) ($compareCounts[$t->id] ?? 0));
            $suggested = $losers->sum(fn (Trim $t): int => (int) ($suggestedCounts[$t->id] ?? 0));

            $totalTrimsToMerge += $losers->count();
            $totalBookingsToRepoint += $bookings;
            $totalFavoritesToRepoint += $favorites;
            $totalCompareToRepoint += $compares;
            $totalSuggestedToRepoint += $suggested;

            $trimPlans[] = [
                'keeper' => $keeper,
                'losers' => $losers,
                'target_vehicle_id' => $vehicleIdRemap[$keeper->vehicle_id] ?? $keeper->vehicle_id,
                'bookings' => $bookings,
                'favorites' => $favorites,
                'compares' => $compares,
                'suggested' => $suggested,
            ];
        }

        // Report summary
        $this->newLine();
        $this->info('=== Deduplication Summary ===');
        $this->line("Duplicate brand groups:   {$brandGroups->count()} (brands to merge: {$totalBrandsToMerge})");
        $this->line("Duplicate vehicle groups: {$vehicleGroups->count()} (vehicles to merge: {$totalVehiclesToMerge})");
        $this->line('Duplicate trim groups:    '.count($trimPlans)." (trims to merge: {$totalTrimsToMerge})");
        $this->line("References to re-point:   bookings={$totalBookingsToRepoint}, favorites={$totalFavoritesToRepoint}, compare_items={$totalCompareToRepoint}, suggested_comparison={$totalSuggestedToRepoint}");

        if ($brandGroups->isNotEmpty()) {
            $this->newLine();
            $this->info('--- Duplicate Brands ---');
            $this->table(
                ['Keeper ID', 'Keeper Name', 'Loser IDs'],
                $brandGroups->map(function (Collection $group): array {
                    $sorted = $this->sortBrandsForKeep($group);
                    $keeper = $sorted->first();
                    $losers = $sorted->slice(1)->map(fn (Brand $b) => "#{$b->id} ({$b->name})")->implode(', ');

                    return [$keeper->id, $keeper->name, $losers];
                })->values()->all()
            );
        }

        if ($vehicleGroups->isNotEmpty()) {
            $this->newLine();
            $this->info('--- Duplicate Vehicles ---');
            $this->table(
                ['Keeper ID', 'Model (Year)', 'Loser IDs'],
                $vehicleGroups->map(function (Collection $group): array {
                    $sorted = $this->sortVehiclesForKeep($group);
                    $keeper = $sorted->first();
                    $losers = $sorted->slice(1)->map(fn (Vehicle $v) => "#{$v->id} ({$v->model} {$v->year})")->implode(', ');

                    return [$keeper->id, "{$keeper->model} ({$keeper->year})", $losers];
                })->values()->all()
            );
        }

        if (! empty($trimPlans)) {
            $this->newLine();
            $this->info('--- Duplicate Trims ---');
            $rows = [];
            foreach ($trimPlans as $plan) {
                /** @var Trim $keeper */
                $keeper = $plan['keeper'];
                $vehicleLabel = $keeper->vehicle
                    ? trim(($keeper->vehicle->brand?->name ?? '').' '.$keeper->vehicle->model.' ('.$keeper->vehicle->year.')')
                    : "Vehicle #{$keeper->vehicle_id}";
                $keeperMeta = sprintf(
                    '#%d %s | %s EGP | %s%s',
                    $keeper->id,
                    $keeper->name,
                    number_format((int) $keeper->price_egp),
                    $keeper->active ? 'active' : 'inactive',
                    $keeper->trashed() ? ' [trashed]' : '',
                );
                $losersMeta = $plan['losers']->map(fn (Trim $t): string => sprintf(
                    '#%d %s | %s EGP | %s%s',
                    $t->id,
                    $t->name,
                    number_format((int) $t->price_egp),
                    $t->active ? 'active' : 'inactive',
                    $t->trashed() ? ' [trashed]' : '',
                ))->implode('; ');
                $refs = "B:{$plan['bookings']} F:{$plan['favorites']} C:{$plan['compares']} S:{$plan['suggested']}";

                $rows[] = [$vehicleLabel, $keeperMeta, $losersMeta, $refs];
            }

            $this->table(['Vehicle', 'Keeper Trim', 'Loser Trim(s)', 'FK Refs (B/F/C/S)'], $rows);
        } else {
            $this->newLine();
            $this->info('No duplicate trims detected.');
        }

        if (! $apply) {
            $this->newLine();
            $this->warn('DRY RUN complete — no database changes were made. Run with --apply to execute.');

            return self::SUCCESS;
        }

        if ($totalBrandsToMerge === 0 && $totalVehiclesToMerge === 0 && $totalTrimsToMerge === 0) {
            $this->info('Nothing to merge. Database is already clean.');

            return self::SUCCESS;
        }

        CatalogEvents::suppress();
        try {
            DB::transaction(function () use ($brandGroups, $vehicleGroups, $trimPlans, $brandIdRemap, $vehicleIdRemap): void {
                $affectedVehicleIds = [];
                $trimIdRemap = [];

                // Step A: Merge duplicate trims first (so moving remaining trims across vehicles never collides)
                foreach ($trimPlans as $plan) {
                    /** @var Trim $keeper */
                    $keeper = Trim::withTrashed()->findOrFail($plan['keeper']->id);
                    $targetVehicleId = (int) $plan['target_vehicle_id'];

                    foreach ($plan['losers'] as $loserSnapshot) {
                        /** @var Trim|null $loser */
                        $loser = Trim::withTrashed()->find($loserSnapshot->id);
                        if (! $loser || $loser->id === $keeper->id) {
                            continue;
                        }

                        $this->mergeCuratedTrimFields($keeper, $loser);
                        $this->repointTrimReferences($loser->id, $keeper->id);
                        $trimIdRemap[$loser->id] = $keeper->id;
                        $affectedVehicleIds[$loser->vehicle_id] = true;

                        // Release unique keys on loser before saving keeper
                        $loser->forceDelete();
                    }

                    $keeper->vehicle_id = $targetVehicleId;
                    $keeper->name = Str::squish((string) $keeper->name);
                    if ($keeper->trashed() && $keeper->active) {
                        $keeper->deleted_at = null;
                    }
                    $keeper->saveQuietly();
                    $affectedVehicleIds[$keeper->vehicle_id] = true;
                }

                // Step B: Update curated AppSettings references (smart_matches, budget_pick_trim_ids)
                if (! empty($trimIdRemap)) {
                    $this->repointAppSettings($trimIdRemap, $vehicleIdRemap);
                }

                // Step C: Merge duplicate vehicles
                foreach ($vehicleGroups as $group) {
                    $sorted = $this->sortVehiclesForKeep($group);
                    /** @var Vehicle $keeper */
                    $keeper = Vehicle::withTrashed()->findOrFail($sorted->first()->id);
                    $keeper->brand_id = $brandIdRemap[$keeper->brand_id] ?? $keeper->brand_id;

                    foreach ($sorted->slice(1) as $loserSnapshot) {
                        /** @var Vehicle|null $loser */
                        $loser = Vehicle::withTrashed()->find($loserSnapshot->id);
                        if (! $loser || $loser->id === $keeper->id) {
                            continue;
                        }

                        $this->mergeCuratedVehicleFields($keeper, $loser);

                        // Move any non-colliding trims from loser vehicle to keeper vehicle
                        $remainingTrims = Trim::withTrashed()->where('vehicle_id', $loser->id)->get();
                        foreach ($remainingTrims as $trim) {
                            $existingOnKeeper = Trim::withTrashed()
                                ->where('vehicle_id', $keeper->id)
                                ->whereRaw('LOWER(TRIM(name)) = ?', [Str::lower(Str::squish((string) $trim->name))])
                                ->first();

                            if ($existingOnKeeper) {
                                $this->mergeCuratedTrimFields($existingOnKeeper, $trim);
                                $this->repointTrimReferences($trim->id, $existingOnKeeper->id);
                                $trim->forceDelete();
                                $existingOnKeeper->saveQuietly();
                            } else {
                                $trim->vehicle_id = $keeper->id;
                                $trim->name = Str::squish((string) $trim->name);
                                $trim->saveQuietly();
                            }
                        }

                        $loser->forceDelete();
                    }

                    $keeper->model = Str::squish((string) $keeper->model);
                    $keeper->saveQuietly();
                    $affectedVehicleIds[$keeper->id] = true;
                }

                // Step D: Merge duplicate brands
                foreach ($brandGroups as $group) {
                    $sorted = $this->sortBrandsForKeep($group);
                    /** @var Brand $keeper */
                    $keeper = Brand::withTrashed()->findOrFail($sorted->first()->id);

                    foreach ($sorted->slice(1) as $loserSnapshot) {
                        /** @var Brand|null $loser */
                        $loser = Brand::withTrashed()->find($loserSnapshot->id);
                        if (! $loser || $loser->id === $keeper->id) {
                            continue;
                        }

                        $this->mergeCuratedBrandFields($keeper, $loser);
                        Vehicle::withTrashed()->where('brand_id', $loser->id)->update(['brand_id' => $keeper->id]);
                        $loser->forceDelete();
                    }

                    $keeper->name = Str::squish((string) $keeper->name);
                    $keeper->saveQuietly();
                }

                // Step E: Recompute starting_price_egp (official price only, no markup) for affected vehicles
                foreach (array_keys($affectedVehicleIds) as $vehicleId) {
                    $vehicle = Vehicle::withTrashed()->find($vehicleId);
                    if (! $vehicle) {
                        continue;
                    }
                    $minOfficialPrice = Trim::where('vehicle_id', $vehicle->id)
                        ->where('active', true)
                        ->where('is_on_hold', false)
                        ->where('price_egp', '>', 0)
                        ->min('price_egp');
                    $vehicle->updateQuietly(['starting_price_egp' => (int) ($minOfficialPrice ?? 0)]);
                }
            }, 3);
        } finally {
            CatalogEvents::resume();
        }

        CatalogEvents::broadcast('Catalog deduplicated');
        $this->newLine();
        $this->info('Deduplication applied successfully.');

        return self::SUCCESS;
    }

    /**
     * Build connected duplicate groups of trims:
     * - Trims sharing the same canonical (vehicle_id, normalized trim name)
     * - Trims sharing the same non-empty normalized legacy_car_id
     *
     * @return list<Collection<int, Trim>>
     */
    private function buildTrimDuplicateGroups(Collection $trims, array $vehicleIdRemap): array
    {
        $parent = [];
        $byId = [];
        foreach ($trims as $trim) {
            $parent[$trim->id] = $trim->id;
            $byId[$trim->id] = $trim;
        }

        $find = function (int $id) use (&$parent, &$find): int {
            while ($parent[$id] !== $id) {
                $parent[$id] = $parent[$parent[$id]];
                $id = $parent[$id];
            }

            return $id;
        };

        $union = function (int $a, int $b) use (&$parent, $find): void {
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                $parent[$rb] = $ra;
            }
        };

        $byVehicleAndName = [];
        $byLegacyCarId = [];

        foreach ($trims as $trim) {
            $canonicalVehicleId = $vehicleIdRemap[$trim->vehicle_id] ?? $trim->vehicle_id;
            $nameKey = $canonicalVehicleId.'|'.Str::lower(Str::squish((string) $trim->name));

            if (isset($byVehicleAndName[$nameKey])) {
                $union($byVehicleAndName[$nameKey], $trim->id);
            } else {
                $byVehicleAndName[$nameKey] = $trim->id;
            }

            $legacyId = Str::lower(Str::squish((string) ($trim->legacy_car_id ?? '')));
            if ($legacyId !== '') {
                if (isset($byLegacyCarId[$legacyId])) {
                    $union($byLegacyCarId[$legacyId], $trim->id);
                } else {
                    $byLegacyCarId[$legacyId] = $trim->id;
                }
            }
        }

        $clusters = [];
        foreach ($trims as $trim) {
            $root = $find($trim->id);
            $clusters[$root][] = $byId[$trim->id];
        }

        $duplicateGroups = [];
        foreach ($clusters as $members) {
            if (count($members) > 1) {
                $duplicateGroups[] = collect($members);
            }
        }

        return $duplicateGroups;
    }

    private function sortBrandsForKeep(Collection $group): Collection
    {
        return $group->sort(function (Brand $a, Brand $b): int {
            $score = static function (Brand $brand): array {
                return [
                    $brand->trashed() ? 0 : 1,
                    $brand->active ? 1 : 0,
                    $brand->external_brand_id !== null ? 1 : 0,
                    filled($brand->logo_url) ? 1 : 0,
                    (filled($brand->name_ar) && $brand->name_ar !== $brand->name) ? 1 : 0,
                    -$brand->id,
                ];
            };

            return $score($b) <=> $score($a);
        })->values();
    }

    private function sortVehiclesForKeep(Collection $group): Collection
    {
        return $group->sort(function (Vehicle $a, Vehicle $b): int {
            $score = static function (Vehicle $vehicle): array {
                return [
                    $vehicle->trashed() ? 0 : 1,
                    $vehicle->active ? 1 : 0,
                    filled($vehicle->external_vehicle_key) ? 1 : 0,
                    filled($vehicle->image_url) ? 1 : 0,
                    (filled($vehicle->model_ar) && $vehicle->model_ar !== $vehicle->model) ? 1 : 0,
                    filled($vehicle->engine_summary) ? 1 : 0,
                    -$vehicle->id,
                ];
            };

            return $score($b) <=> $score($a);
        })->values();
    }

    private function sortTrimsForKeep(
        Collection $group,
        Collection $bookingCounts,
        Collection $favoriteCounts,
        Collection $compareCounts,
    ): Collection {
        return $group->sort(function (Trim $a, Trim $b) use ($bookingCounts, $favoriteCounts, $compareCounts): int {
            $score = function (Trim $t) use ($bookingCounts, $favoriteCounts, $compareCounts): array {
                $curatedScore = 0;
                $curatedScore += $this->hasNonEmptyArray($t->gallery) ? 3 : 0;
                $curatedScore += $this->hasNonEmptyNestedData($t->specs) ? 3 : 0;
                $curatedScore += $this->hasNonEmptyArray($t->highlights) ? 2 : 0;
                $curatedScore += $this->hasNonEmptyNestedData($t->metrics) ? 2 : 0;
                $curatedScore += (filled($t->name_ar) && $t->name_ar !== $t->name) ? 2 : 0;
                $curatedScore += filled($t->subtitle) ? 1 : 0;
                $curatedScore += filled($t->view_360_url) ? 1 : 0;
                $curatedScore += $t->in_test_drive_fleet ? 1 : 0;
                $curatedScore += $t->is_most_popular ? 1 : 0;
                $curatedScore += filled($t->financing_notes) ? 1 : 0;

                $refScore = (int) ($bookingCounts[$t->id] ?? 0)
                    + (int) ($favoriteCounts[$t->id] ?? 0)
                    + (int) ($compareCounts[$t->id] ?? 0);

                return [
                    $t->trashed() ? 0 : 1,
                    $t->active ? 1 : 0,
                    $t->price_egp > 0 ? 1 : 0,
                    $curatedScore,
                    filled($t->external_trim_key) ? 1 : 0,
                    filled($t->legacy_car_id) ? 1 : 0,
                    $refScore,
                    -$t->id,
                ];
            };

            return $score($b) <=> $score($a);
        })->values();
    }

    private function mergeCuratedTrimFields(Trim $keeper, Trim $loser): void
    {
        if (blank($keeper->legacy_car_id) && filled($loser->legacy_car_id)) {
            $keeper->legacy_car_id = $loser->legacy_car_id;
        }
        if (blank($keeper->external_trim_key) && filled($loser->external_trim_key)) {
            $keeper->external_trim_key = $loser->external_trim_key;
        }
        if ((blank($keeper->name_ar) || $keeper->name_ar === $keeper->name) && filled($loser->name_ar) && $loser->name_ar !== $loser->name) {
            $keeper->name_ar = $loser->name_ar;
        }
        if ($keeper->price_egp <= 0 && $loser->price_egp > 0) {
            $keeper->price_egp = $loser->price_egp;
        }

        foreach ([
            'original_price_egp', 'total_price', 'booking_deposit', 'zero_interest_price',
            'price_9pct', 'colors', 'financing_notes', 'subtitle', 'view_360_url',
        ] as $field) {
            if (blank($keeper->{$field}) && filled($loser->{$field})) {
                $keeper->{$field} = $loser->{$field};
            }
        }

        if (! $this->hasNonEmptyArray($keeper->gallery) && $this->hasNonEmptyArray($loser->gallery)) {
            $keeper->gallery = $loser->gallery;
        }
        if (! $this->hasNonEmptyArray($keeper->highlights) && $this->hasNonEmptyArray($loser->highlights)) {
            $keeper->highlights = $loser->highlights;
        }
        if (! $this->hasNonEmptyNestedData($keeper->specs) && $this->hasNonEmptyNestedData($loser->specs)) {
            $keeper->specs = $loser->specs;
        }
        if (! $this->hasNonEmptyNestedData($keeper->metrics) && $this->hasNonEmptyNestedData($loser->metrics)) {
            $keeper->metrics = $loser->metrics;
        }

        foreach (['is_most_popular', 'has_360_view', 'in_test_drive_fleet'] as $boolField) {
            if (! $keeper->{$boolField} && $loser->{$boolField}) {
                $keeper->{$boolField} = true;
            }
        }

        if ((int) $keeper->fleet_sort === 0 && (int) $loser->fleet_sort > 0) {
            $keeper->fleet_sort = $loser->fleet_sort;
        }

        if (blank($keeper->suggested_comparison_trim_id) && filled($loser->suggested_comparison_trim_id) && (int) $loser->suggested_comparison_trim_id !== $keeper->id) {
            $keeper->suggested_comparison_trim_id = $loser->suggested_comparison_trim_id;
        }
    }

    private function mergeCuratedVehicleFields(Vehicle $keeper, Vehicle $loser): void
    {
        if (blank($keeper->external_vehicle_key) && filled($loser->external_vehicle_key)) {
            $keeper->external_vehicle_key = $loser->external_vehicle_key;
        }
        if ((blank($keeper->model_ar) || $keeper->model_ar === $keeper->model) && filled($loser->model_ar) && $loser->model_ar !== $loser->model) {
            $keeper->model_ar = $loser->model_ar;
        }
        if ((blank($keeper->category) || in_array($keeper->category, ['Uncategorized', 'Other'], true)) && filled($loser->category) && ! in_array($loser->category, ['Uncategorized', 'Other'], true)) {
            $keeper->category = $loser->category;
        }
        foreach (['image_url', 'engine_summary', 'monthly_from_egp', 'badge'] as $field) {
            if (blank($keeper->{$field}) && filled($loser->{$field})) {
                $keeper->{$field} = $loser->{$field};
            }
        }
    }

    private function mergeCuratedBrandFields(Brand $keeper, Brand $loser): void
    {
        if ($keeper->external_brand_id === null && $loser->external_brand_id !== null) {
            $keeper->external_brand_id = $loser->external_brand_id;
        }
        if ((blank($keeper->name_ar) || $keeper->name_ar === $keeper->name) && filled($loser->name_ar) && $loser->name_ar !== $loser->name) {
            $keeper->name_ar = $loser->name_ar;
        }
        foreach (['tagline', 'tagline_ar', 'logo_url'] as $field) {
            if (blank($keeper->{$field}) && filled($loser->{$field})) {
                $keeper->{$field} = $loser->{$field};
            }
        }
    }

    private function repointTrimReferences(int $loserId, int $keeperId): void
    {
        // 1. bookings
        DB::table('bookings')->where('trim_id', $loserId)->update(['trim_id' => $keeperId]);

        // 2. favorites (PK: user_id, trim_id) — avoid composite PK collision
        $existingFavUsers = DB::table('favorites')->where('trim_id', $keeperId)->pluck('user_id')->all();
        if (! empty($existingFavUsers)) {
            DB::table('favorites')
                ->where('trim_id', $loserId)
                ->whereIn('user_id', $existingFavUsers)
                ->delete();
        }
        DB::table('favorites')->where('trim_id', $loserId)->update(['trim_id' => $keeperId]);

        // 3. compare_items (UNIQUE: user_id, trim_id) — avoid unique collision
        $existingCompareUsers = DB::table('compare_items')->where('trim_id', $keeperId)->pluck('user_id')->all();
        if (! empty($existingCompareUsers)) {
            DB::table('compare_items')
                ->where('trim_id', $loserId)
                ->whereIn('user_id', $existingCompareUsers)
                ->delete();
        }
        DB::table('compare_items')->where('trim_id', $loserId)->update(['trim_id' => $keeperId]);

        // 4. trims.suggested_comparison_trim_id
        DB::table('trims')->where('suggested_comparison_trim_id', $loserId)->update(['suggested_comparison_trim_id' => $keeperId]);
        DB::table('trims')->where('id', $keeperId)->where('suggested_comparison_trim_id', $keeperId)->update(['suggested_comparison_trim_id' => null]);
    }

    private function repointAppSettings(array $trimIdRemap, array $vehicleIdRemap): void
    {
        $budgetIds = AppSetting::get('budget_pick_trim_ids');
        if (is_array($budgetIds) && ! empty($budgetIds)) {
            $updated = array_values(array_unique(array_map(
                fn ($id) => (int) ($trimIdRemap[(int) $id] ?? (int) $id),
                $budgetIds,
            )));
            AppSetting::put('budget_pick_trim_ids', $updated);
        }

        $smartMatches = AppSetting::get('smart_matches');
        if (is_array($smartMatches) && ! empty($smartMatches)) {
            $seen = [];
            $updated = [];
            foreach ($smartMatches as $row) {
                if (! is_array($row) || empty($row['trim_id'])) {
                    continue;
                }
                $newId = (int) ($trimIdRemap[(int) $row['trim_id']] ?? (int) $row['trim_id']);
                if (isset($seen[$newId])) {
                    continue;
                }
                $seen[$newId] = true;
                $row['trim_id'] = $newId;
                $updated[] = $row;
            }
            AppSetting::put('smart_matches', $updated);
        }

        if (! empty($vehicleIdRemap)) {
            $heroIds = AppSetting::get('home_hero_vehicle_ids');
            if (is_array($heroIds) && ! empty($heroIds)) {
                $updated = array_values(array_unique(array_map(
                    fn ($id) => (int) ($vehicleIdRemap[(int) $id] ?? (int) $id),
                    $heroIds,
                )));
                AppSetting::put('home_hero_vehicle_ids', $updated);
            }
        }
    }

    private function hasNonEmptyArray(mixed $value): bool
    {
        return is_array($value) && ! empty(array_filter($value, fn ($v) => filled($v)));
    }

    private function hasNonEmptyNestedData(mixed $value): bool
    {
        if (! is_array($value) || empty($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (is_array($item)) {
                if ($this->hasNonEmptyNestedData($item)) {
                    return true;
                }
            } elseif (filled($item) && $item !== 0 && $item !== '0') {
                return true;
            }
        }

        return false;
    }
}
