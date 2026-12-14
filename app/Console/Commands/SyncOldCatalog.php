<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\Trim;
use App\Models\Vehicle;
use App\Services\CatalogYearWindowPruner;
use App\Support\CatalogEvents;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

#[Signature('catalog:sync')]
#[Description('Sync catalog data from Sales Portal (eltarek-pricing)')]
class SyncOldCatalog extends Command
{
    private const PLACEHOLDER_CATEGORIES = ['', 'uncategorized', 'other'];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Starting catalog sync...');

        $url = trim((string) config('services.catalog_sync.url', ''));
        $token = trim((string) config('services.catalog_sync.token', ''));
        $minPriceEgp = max(0, (int) config('services.catalog_sync.min_price_egp', 200000));
        $yearWindow = CatalogYearWindowPruner::window();
        $minYear = $yearWindow['min'];
        $maxYear = $yearWindow['max'];

        if ($url === '') {
            Log::error('Catalog sync aborted: services.catalog_sync.url is not configured.');
            $this->error('Catalog sync URL is not configured.');

            return self::FAILURE;
        }

        try {
            $request = Http::timeout(60)->acceptJson()->retry(2, 500, throw: false);
            if ($token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->get($url);

            if (! $response->successful()) {
                Log::error('Catalog sync failed to fetch data from Sales Portal.', [
                    'url' => $url,
                    'status' => $response->status(),
                    'body' => Str::limit($response->body(), 500),
                ]);
                $this->error('Failed to fetch data. HTTP Status: '.$response->status());

                return self::FAILURE;
            }

            $data = $response->json('data');

            if (! is_array($data) || empty($data)) {
                Log::warning('Catalog sync received empty data payload; skipping reconciliation.', [
                    'url' => $url,
                ]);
                $this->warn('No data found to sync.');

                return self::SUCCESS;
            }

            // Merge groups sharing the same canonical external_vehicle_key even if
            // eltarek-pricing split them by model casing or category.
            $mergedVehicles = $this->normalizeAndMergePayload($data, $minYear, $maxYear, $minPriceEgp);

            if (empty($mergedVehicles)) {
                Log::warning('Catalog sync payload yielded 0 valid vehicle groups after filtering; skipping reconciliation.', [
                    'min_year' => $minYear,
                    'max_year' => $maxYear,
                ]);
                $this->warn("No valid vehicle groups found in rolling window {$minYear}-{$maxYear}.");

                return self::SUCCESS;
            }

            $syncTimestamp = now();
            $seenExternalTrimKeys = [];
            $affectedVehicleIds = [];
            $stats = [
                'created' => 0,
                'updated' => 0,
                'deactivated' => 0,
                'reconciled_deactivated' => 0,
                'skipped_low_price' => 0,
                'purged_vehicles' => 0,
                'purged_trims' => 0,
                'soft_deleted_vehicles' => 0,
                'soft_deleted_trims' => 0,
            ];

            CatalogEvents::suppress();
            try {
                Brand::withoutEvents(function () use (
                    $mergedVehicles,
                    $minYear,
                    $maxYear,
                    $minPriceEgp,
                    $syncTimestamp,
                    &$seenExternalTrimKeys,
                    &$affectedVehicleIds,
                    &$stats,
                ): void {
                    Vehicle::withoutEvents(function () use (
                        $mergedVehicles,
                        $minYear,
                        $maxYear,
                        $minPriceEgp,
                        $syncTimestamp,
                        &$seenExternalTrimKeys,
                        &$affectedVehicleIds,
                        &$stats,
                    ): void {
                        Trim::withoutEvents(function () use (
                            $mergedVehicles,
                            $minYear,
                            $maxYear,
                            $minPriceEgp,
                            $syncTimestamp,
                            &$seenExternalTrimKeys,
                            &$affectedVehicleIds,
                            &$stats,
                        ): void {
                            $this->withProgressBar($mergedVehicles, function (array $group) use (
                                $minPriceEgp,
                                $syncTimestamp,
                                &$seenExternalTrimKeys,
                                &$affectedVehicleIds,
                                &$stats,
                            ): void {
                                DB::transaction(function () use (
                                    $group,
                                    $minPriceEgp,
                                    $syncTimestamp,
                                    &$seenExternalTrimKeys,
                                    &$affectedVehicleIds,
                                    &$stats,
                                ): void {
                                    $brand = $this->upsertBrand(
                                        $group['brand_id'],
                                        $group['brand_name'],
                                        $group['brand_name_ar'],
                                    );

                                    $vehicle = $this->upsertVehicle($brand, $group, $minPriceEgp);
                                    if (! $vehicle) {
                                        return;
                                    }

                                    $affectedVehicleIds[$vehicle->id] = true;

                                    foreach ($group['trims'] as $trimPayload) {
                                        $result = $this->upsertTrim($vehicle, $trimPayload, $minPriceEgp, $syncTimestamp);
                                        if ($result !== null) {
                                            $seenExternalTrimKeys[$result['external_trim_key']] = true;
                                            if ($result['previous_vehicle_id'] !== null) {
                                                $affectedVehicleIds[$result['previous_vehicle_id']] = true;
                                            }
                                            $affectedVehicleIds[$result['vehicle_id']] = true;
                                            if ($result['action'] === 'created') {
                                                $stats['created']++;
                                            } elseif ($result['action'] === 'updated') {
                                                $stats['updated']++;
                                            }
                                            if ($result['deactivated']) {
                                                $stats['deactivated']++;
                                            }
                                        } else {
                                            $stats['skipped_low_price']++;
                                        }
                                    }
                                }, 3);
                            });

                            // Full reconciliation: deactivate synced trims missing from this valid payload (respecting manual overrides)
                            $seenKeys = array_keys($seenExternalTrimKeys);
                            if (! empty($seenKeys)) {
                                $staleTrims = Trim::whereNotNull('external_trim_key')
                                    ->whereNotIn('external_trim_key', $seenKeys)
                                    ->where('active', true)
                                    ->where('active_manual_override', false)
                                    ->get(['id', 'vehicle_id']);

                                if ($staleTrims->isNotEmpty()) {
                                    foreach ($staleTrims as $staleTrim) {
                                        $affectedVehicleIds[$staleTrim->vehicle_id] = true;
                                    }

                                    Trim::whereIn('id', $staleTrims->pluck('id')->all())
                                        ->update(['active' => false]);
                                    $stats['reconciled_deactivated'] = $staleTrims->count();
                                    $stats['deactivated'] += $staleTrims->count();
                                }
                            }

                            // Automatic year-rollover cleanup: purge out-of-window vehicles/trims
                            // (preserving any trims tied to historical bookings via soft-delete + deactivation)
                            if (! empty($seenKeys)) {
                                $pruneStats = CatalogYearWindowPruner::prune($minYear, $maxYear);
                                $stats['purged_vehicles'] = $pruneStats['purged_vehicles'];
                                $stats['purged_trims'] = $pruneStats['purged_trims'];
                                $stats['soft_deleted_vehicles'] = $pruneStats['soft_deleted_vehicles'];
                                $stats['soft_deleted_trims'] = $pruneStats['soft_deleted_trims'];
                            }

                            // Recompute starting_price_egp (official price only) and sync vehicles.active
                            $vehicleIds = array_keys($affectedVehicleIds);
                            if (! empty($vehicleIds)) {
                                $vehiclesToRefresh = Vehicle::withTrashed()->whereIn('id', $vehicleIds)->get();

                                foreach ($vehiclesToRefresh as $vehicle) {
                                    $minOfficialPrice = (int) (Trim::where('vehicle_id', $vehicle->id)
                                        ->where('active', true)
                                        ->where('is_on_hold', false)
                                        ->where('price_egp', '>', 0)
                                        ->min('price_egp') ?? 0);

                                    $hasActivePricedTrim = Trim::where('vehicle_id', $vehicle->id)
                                        ->where('active', true)
                                        ->where('price_egp', '>', 0)
                                        ->exists();

                                    $updates = ['starting_price_egp' => $minOfficialPrice];
                                    if ($vehicle->external_vehicle_key !== null) {
                                        $updates['active'] = $hasActivePricedTrim;
                                    }

                                    $vehicle->update($updates);
                                }
                            }
                        });
                    });
                });
            } finally {
                CatalogEvents::resume();
            }

            $this->newLine();
            $this->info('Catalog sync completed successfully.');
            $this->line(sprintf(
                'Summary: window=%d-%d, groups=%d, created=%d, updated=%d, deactivated=%d (reconciled=%d), skipped_low_price=%d, purged_vehicles=%d, purged_trims=%d, soft_deleted_booked_vehicles=%d, soft_deleted_booked_trims=%d',
                $minYear,
                $maxYear,
                count($mergedVehicles),
                $stats['created'],
                $stats['updated'],
                $stats['deactivated'],
                $stats['reconciled_deactivated'],
                $stats['skipped_low_price'],
                $stats['purged_vehicles'],
                $stats['purged_trims'],
                $stats['soft_deleted_vehicles'],
                $stats['soft_deleted_trims'],
            ));

            CatalogEvents::broadcast('Catalog synced');

            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('Catalog sync encountered an unhandled exception: '.$e->getMessage(), [
                'url' => $url,
                'exception' => $e,
            ]);
            $this->error('An error occurred during sync: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Normalize payload entries and merge groups sharing the same canonical external_vehicle_key.
     *
     * @param  array<int, array<string, mixed>>  $data
     * @return array<string, array<string, mixed>>
     */
    private function normalizeAndMergePayload(array $data, int $minYear, int $maxYear, int $minPriceEgp): array
    {
        $merged = [];

        foreach ($data as $item) {
            if (! is_array($item)) {
                continue;
            }

            $brandData = is_array($item['brand'] ?? null) ? $item['brand'] : [];
            $rawBrandId = $brandData['id'] ?? $item['brand_id'] ?? null;
            if ($rawBrandId === null || ! is_numeric($rawBrandId)) {
                continue;
            }
            $brandId = (int) $rawBrandId;
            if ($brandId <= 0) {
                continue;
            }

            $brandName = Str::squish((string) ($brandData['name'] ?? $item['brand_name'] ?? ''));
            if ($brandName === '') {
                continue;
            }
            $brandNameAr = Str::squish((string) ($brandData['name_ar'] ?? $brandName));

            $model = Str::squish((string) ($item['model'] ?? ''));
            $modelAr = Str::squish((string) ($item['model_ar'] ?? $model));
            $year = (int) ($item['year'] ?? 0);

            if ($model === '' || $year < $minYear || $year > $maxYear) {
                continue;
            }

            if ($this->mentionsOutOfWindowYear($model.' '.$modelAr, $minYear, $maxYear)) {
                continue;
            }

            $category = Str::squish((string) ($item['category'] ?? ''));
            $externalVehicleKey = "{$brandId}:".Str::lower($model).":{$year}";

            if (! isset($merged[$externalVehicleKey])) {
                $merged[$externalVehicleKey] = [
                    'external_vehicle_key' => $externalVehicleKey,
                    'brand_id' => $brandId,
                    'brand_name' => $brandName,
                    'brand_name_ar' => $brandNameAr,
                    'model' => $model,
                    'model_ar' => $modelAr !== '' ? $modelAr : $model,
                    'year' => $year,
                    'category' => $category,
                    'trims' => [],
                ];
            } elseif ($this->isPlaceholderCategory($merged[$externalVehicleKey]['category']) && ! $this->isPlaceholderCategory($category)) {
                $merged[$externalVehicleKey]['category'] = $category;
            }

            $trims = $item['trims'] ?? [];
            if (! is_array($trims)) {
                continue;
            }

            foreach ($trims as $trimData) {
                if (! is_array($trimData)) {
                    continue;
                }

                if (isset($trimData['year']) && is_numeric($trimData['year'])) {
                    $trimYear = (int) $trimData['year'];
                    if ($trimYear < $minYear || $trimYear > $maxYear) {
                        continue;
                    }
                }

                $trimName = Str::squish((string) ($trimData['name'] ?? ''));
                if ($trimName === '') {
                    continue;
                }

                if ($this->mentionsOutOfWindowYear($trimName, $minYear, $maxYear)) {
                    continue;
                }

                $crmId = trim((string) ($trimData['crm_id'] ?? ''));
                $externalTrimKey = $crmId !== ''
                    ? 'crm:'.$crmId
                    : 'code:'.Str::lower($trimName);

                $priceEgp = max(0, (int) round((float) ($trimData['price_egp'] ?? 0)));
                $sourceActive = array_key_exists('active', $trimData) ? (bool) $trimData['active'] : true;
                $effectiveActive = $sourceActive && $priceEgp >= $minPriceEgp;

                $normalizedTrim = [
                    'external_trim_key' => $externalTrimKey,
                    'crm_id' => $crmId !== '' ? $crmId : null,
                    'name' => $trimName,
                    'name_ar' => Str::squish((string) ($trimData['name_ar'] ?? $trimName)),
                    'price_egp' => $priceEgp,
                    'active' => $effectiveActive,
                    'highlights' => is_array($trimData['highlights'] ?? null) ? $trimData['highlights'] : [],
                    'specs' => is_array($trimData['specs'] ?? null) ? $trimData['specs'] : [],
                    'metrics' => is_array($trimData['metrics'] ?? null) ? $trimData['metrics'] : [],
                    'gallery' => is_array($trimData['gallery'] ?? null) ? $trimData['gallery'] : [],
                ];

                if (! isset($merged[$externalVehicleKey]['trims'][$externalTrimKey])) {
                    $merged[$externalVehicleKey]['trims'][$externalTrimKey] = $normalizedTrim;
                } else {
                    // If duplicate trim key appears across split groups in the payload, prefer active and valid price
                    $existing = $merged[$externalVehicleKey]['trims'][$externalTrimKey];
                    if ((! $existing['active'] && $normalizedTrim['active'])
                        || ($existing['active'] === $normalizedTrim['active'] && $normalizedTrim['price_egp'] > $existing['price_egp'])) {
                        $merged[$externalVehicleKey]['trims'][$externalTrimKey] = $normalizedTrim;
                    }
                }
            }
        }

        // Drop groups that ended up with zero trims
        return array_filter($merged, static fn (array $group): bool => ! empty($group['trims']));
    }

    private function upsertBrand(int $externalBrandId, string $brandName, string $brandNameAr): Brand
    {
        $brand = Brand::withTrashed()
            ->where('external_brand_id', $externalBrandId)
            ->first();

        if (! $brand) {
            $brand = Brand::withTrashed()
                ->whereRaw('LOWER(TRIM(name)) = ?', [Str::lower($brandName)])
                ->first();
        }

        if (! $brand) {
            return Brand::create([
                'external_brand_id' => $externalBrandId,
                'name' => $brandName,
                'name_ar' => $brandNameAr !== '' ? $brandNameAr : $brandName,
                'active' => true,
            ]);
        }

        $updates = [];
        if ($brand->external_brand_id !== $externalBrandId) {
            $updates['external_brand_id'] = $externalBrandId;
        }

        if ($brand->name !== $brandName) {
            $nameCollision = Brand::withTrashed()
                ->where('id', '!=', $brand->id)
                ->whereRaw('LOWER(TRIM(name)) = ?', [Str::lower($brandName)])
                ->exists();

            if (! $nameCollision) {
                $updates['name'] = $brandName;
            }
        }

        // Preserve admin-curated Arabic brand name; only backfill if currently blank
        if (blank($brand->name_ar) && $brandNameAr !== '') {
            $updates['name_ar'] = $brandNameAr;
        }

        if (! empty($updates)) {
            $brand->update($updates);
        }

        if ($brand->trashed()) {
            $brand->restore();
        }

        return $brand;
    }

    private function upsertVehicle(Brand $brand, array $group, int $minPriceEgp): ?Vehicle
    {
        $externalVehicleKey = $group['external_vehicle_key'];
        $model = $group['model'];
        $modelAr = $group['model_ar'];
        $year = $group['year'];
        $sourceCategory = $group['category'];

        $vehicle = Vehicle::withTrashed()
            ->where('external_vehicle_key', $externalVehicleKey)
            ->first();

        if (! $vehicle) {
            $vehicle = Vehicle::withTrashed()
                ->where('brand_id', $brand->id)
                ->where('year', $year)
                ->whereRaw('LOWER(TRIM(model)) = ?', [Str::lower($model)])
                ->first();
        }

        $hasCreateWorthyTrim = collect($group['trims'])->contains(
            static fn (array $t): bool => $t['price_egp'] >= $minPriceEgp
        );

        if (! $vehicle) {
            if (! $hasCreateWorthyTrim) {
                return null;
            }

            return Vehicle::create([
                'brand_id' => $brand->id,
                'external_vehicle_key' => $externalVehicleKey,
                'model' => $model,
                'model_ar' => $modelAr !== '' ? $modelAr : $model,
                'year' => $year,
                'category' => ! $this->isPlaceholderCategory($sourceCategory) ? $sourceCategory : 'Other',
                'starting_price_egp' => 0,
                'active' => true,
            ]);
        }

        // UPDATE: strictly sync-owned fields only — NEVER overwrite model_ar or curated fields
        $updates = [];
        if ($vehicle->external_vehicle_key !== $externalVehicleKey) {
            $updates['external_vehicle_key'] = $externalVehicleKey;
        }

        if ($vehicle->brand_id !== $brand->id || $vehicle->model !== $model || (int) $vehicle->year !== $year) {
            $identityCollision = Vehicle::withTrashed()
                ->where('id', '!=', $vehicle->id)
                ->where('brand_id', $brand->id)
                ->where('year', $year)
                ->whereRaw('LOWER(TRIM(model)) = ?', [Str::lower($model)])
                ->exists();

            if (! $identityCollision) {
                $updates['brand_id'] = $brand->id;
                $updates['model'] = $model;
                $updates['year'] = $year;
            } else {
                Log::warning('Catalog sync skipped vehicle identity update due to duplicate vehicle row. Run catalog:deduplicate.', [
                    'vehicle_id' => $vehicle->id,
                    'external_vehicle_key' => $externalVehicleKey,
                ]);
            }
        }

        // Only update category if currently empty / Uncategorized / Other AND source provides a non-empty value
        if ($this->isPlaceholderCategory((string) $vehicle->category) && ! $this->isPlaceholderCategory($sourceCategory)) {
            $updates['category'] = $sourceCategory;
        }

        if (! empty($updates)) {
            $vehicle->update($updates);
        }

        if ($vehicle->trashed() && $hasCreateWorthyTrim) {
            $vehicle->restore();
        }

        return $vehicle;
    }

    /**
     * @return array{external_trim_key: string, vehicle_id: int, previous_vehicle_id: ?int, action: string, deactivated: bool}|null
     */
    private function upsertTrim(Vehicle $vehicle, array $trimPayload, int $minPriceEgp, \Illuminate\Support\Carbon $syncTimestamp): ?array
    {
        $externalTrimKey = $trimPayload['external_trim_key'];
        $crmId = $trimPayload['crm_id'];
        $trimName = $trimPayload['name'];
        $priceEgp = $trimPayload['price_egp'];
        $effectiveActive = $trimPayload['active'];

        $trim = Trim::withTrashed()
            ->where('external_trim_key', $externalTrimKey)
            ->first();

        if (! $trim && $crmId !== null) {
            $trim = Trim::withTrashed()
                ->where('legacy_car_id', $crmId)
                ->first();
        }

        if (! $trim) {
            $targetNormalizedName = Str::lower($trimName);
            $trim = Trim::withTrashed()
                ->where('vehicle_id', $vehicle->id)
                ->get()
                ->first(static fn (Trim $candidate): bool => Str::lower(Str::squish((string) $candidate->name)) === $targetNormalizedName);
        }

        if (! $trim) {
            if ($priceEgp < $minPriceEgp) {
                return null;
            }

            $created = Trim::create([
                'vehicle_id' => $vehicle->id,
                'legacy_car_id' => $crmId,
                'external_trim_key' => $externalTrimKey,
                'name' => $trimName,
                'name_ar' => $trimPayload['name_ar'] !== '' ? $trimPayload['name_ar'] : $trimName,
                'price_egp' => $priceEgp,
                'markup_percentage' => 0.0,
                'highlights' => $trimPayload['highlights'],
                'specs' => $trimPayload['specs'],
                'metrics' => $trimPayload['metrics'],
                'gallery' => $trimPayload['gallery'],
                'active' => $effectiveActive,
                'last_synced_at' => $syncTimestamp,
            ]);

            return [
                'external_trim_key' => $externalTrimKey,
                'vehicle_id' => $created->vehicle_id,
                'previous_vehicle_id' => null,
                'action' => 'created',
                'deactivated' => false,
            ];
        }

        // UPDATE: strictly sync-owned fields only — NEVER overwrite curated fields or manual active overrides!
        $wasActive = (bool) $trim->active;
        $previousVehicleId = $trim->vehicle_id !== $vehicle->id ? (int) $trim->vehicle_id : null;

        $updates = [
            'external_trim_key' => $externalTrimKey,
            'price_egp' => $priceEgp,
            'last_synced_at' => $syncTimestamp,
        ];

        if (! $trim->active_manual_override) {
            $updates['active'] = $effectiveActive;
        }

        $resultingActive = $trim->active_manual_override ? $wasActive : $effectiveActive;

        if ($crmId !== null) {
            $updates['legacy_car_id'] = $crmId;
        }

        if ($trim->vehicle_id !== $vehicle->id || $trim->name !== $trimName) {
            $identityCollision = Trim::withTrashed()
                ->where('id', '!=', $trim->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereRaw('LOWER(TRIM(name)) = ?', [Str::lower($trimName)])
                ->exists();

            if (! $identityCollision) {
                $updates['vehicle_id'] = $vehicle->id;
                $updates['name'] = $trimName;
            } else {
                Log::warning('Catalog sync skipped trim name/vehicle update due to duplicate trim row. Run catalog:deduplicate.', [
                    'trim_id' => $trim->id,
                    'vehicle_id' => $vehicle->id,
                    'external_trim_key' => $externalTrimKey,
                ]);
            }
        }

        $trim->update($updates);

        if ($trim->trashed() && $resultingActive) {
            $trim->restore();
        }

        return [
            'external_trim_key' => $externalTrimKey,
            'vehicle_id' => (int) $trim->vehicle_id,
            'previous_vehicle_id' => $previousVehicleId,
            'action' => 'updated',
            'deactivated' => $wasActive && ! $resultingActive,
        ];
    }

    private function isPlaceholderCategory(string $category): bool
    {
        return in_array(Str::lower(Str::squish($category)), self::PLACEHOLDER_CATEGORIES, true);
    }

    /**
     * Detect embedded model years (2010–2099) that fall outside the allowed rolling window.
     * Deliberately excludes 2000–2009 so engine displacements ("2000 CC") and model codes ("2008") never false-match.
     */
    private function mentionsOutOfWindowYear(string $text, int $minYear, int $maxYear): bool
    {
        if (! preg_match_all('/\b(20[1-9]\d)\b/', $text, $matches)) {
            return false;
        }

        foreach ($matches[1] as $matchedYear) {
            $yearInt = (int) $matchedYear;
            if ($yearInt < $minYear || $yearInt > $maxYear) {
                return true;
            }
        }

        return false;
    }
}
