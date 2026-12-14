<?php

namespace App\Services;

use App\Models\Trim;
use App\Models\Vehicle;
use App\Support\CatalogEvents;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SpecsSyncProcessor
{
    public function __construct(
        private readonly ConsumerProtectionSpecsMapper $mapper,
    ) {}

    /**
     * Match, map, and persist bilingual specs from a batch of Consumer Protection System car records.
     *
     * Supports both nested `/api/export-specs` items (`specs: {...}`, `trim`, `brand_name`) and
     * flat `Car` objects (`trims`, top-level spec columns).
     *
     * @param  array<int, mixed>  $cars
     * @return array{
     *     dry_run: bool,
     *     window: array{min: int, current: int, max: int},
     *     received: int,
     *     matched: int,
     *     updated: int,
     *     unchanged: int,
     *     unmatched: int,
     *     skipped_empty_specs: int,
     *     skipped_out_of_window: int,
     *     active_updated: int,
     *     activated: int,
     *     deactivated: int,
     *     engine_summaries_backfilled: int,
     *     match_by_crm_key: int,
     *     match_by_legacy_id: int,
     *     match_by_sales_code: int,
     *     match_by_fallback_name: int
     * }
     */
    public function process(array $cars, bool $dryRun = false): array
    {
        $yearWindow = CatalogYearWindowPruner::window();
        $minYear = $yearWindow['min'];
        $maxYear = $yearWindow['max'];

        $stats = [
            'dry_run' => $dryRun,
            'window' => $yearWindow,
            'received' => count($cars),
            'matched' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'unmatched' => 0,
            'skipped_empty_specs' => 0,
            'skipped_out_of_window' => 0,
            'active_updated' => 0,
            'activated' => 0,
            'deactivated' => 0,
            'engine_summaries_backfilled' => 0,
            'match_by_crm_key' => 0,
            'match_by_legacy_id' => 0,
            'match_by_sales_code' => 0,
            'match_by_fallback_name' => 0,
        ];

        if (empty($cars)) {
            return $stats;
        }

        // Preload non-trashed trims inside the rolling 3-year window for deterministic, N+1-free matching.
        $trims = Trim::with('vehicle.brand')
            ->whereHas('vehicle', static function ($query) use ($minYear, $maxYear): void {
                $query->whereBetween('year', [$minYear, $maxYear]);
            })
            ->get();

        $indexes = $this->buildLookupIndexes($trims);
        $backfilledVehicleIds = [];
        $activeChangedVehicleIds = [];

        CatalogEvents::suppress();
        try {
            Trim::withoutEvents(function () use ($cars, $indexes, $dryRun, $minYear, $maxYear, &$stats, &$backfilledVehicleIds, &$activeChangedVehicleIds): void {
                Vehicle::withoutEvents(function () use ($cars, $indexes, $dryRun, $minYear, $maxYear, &$stats, &$backfilledVehicleIds, &$activeChangedVehicleIds): void {
                    foreach ($cars as $item) {
                        if (! is_array($item)) {
                            $stats['unmatched']++;

                            continue;
                        }

                        // Enforce the rolling 3-year window on incoming records when year is provided.
                        if (isset($item['year']) && is_numeric($item['year'])) {
                            $itemYear = (int) $item['year'];
                            if ($itemYear > 0 && ($itemYear < $minYear || $itemYear > $maxYear)) {
                                $stats['skipped_out_of_window']++;

                                continue;
                            }
                        }

                        [$trim, $matchMethod] = $this->matchTrim($item, $indexes);

                        if ($trim === null) {
                            $stats['unmatched']++;

                            continue;
                        }

                        $stats['matched']++;
                        if ($matchMethod !== null && isset($stats[$matchMethod])) {
                            $stats[$matchMethod]++;
                        }

                        $rawSpecs = is_array($item['specs'] ?? null) ? $item['specs'] : $item;
                        $existingSpecs = is_array($trim->specs) ? $trim->specs : [];
                        $mappedSpecs = $this->mapper->map($rawSpecs, $existingSpecs);

                        $specsChanged = false;
                        if ($mappedSpecs === null) {
                            $stats['skipped_empty_specs']++;
                        } elseif ($mappedSpecs === $existingSpecs) {
                            $stats['unchanged']++;
                        } else {
                            $specsChanged = true;
                            $stats['updated']++;
                        }

                        // Auto-manage `active` based on whether the trim has specs, respecting manual admin overrides.
                        $resultingSpecs = $mappedSpecs ?? $existingSpecs;
                        $hasSpecs = $trim->hasSpecs($resultingSpecs);
                        $activeChanged = ! $trim->active_manual_override && ((bool) $trim->active !== $hasSpecs);

                        if ($activeChanged) {
                            $stats['active_updated']++;
                            if ($hasSpecs) {
                                $stats['activated']++;
                            } else {
                                $stats['deactivated']++;
                            }
                        }

                        if ($specsChanged || $activeChanged) {
                            if ($specsChanged) {
                                $trim->specs = $mappedSpecs;
                            }
                            if ($activeChanged) {
                                $trim->active = $hasSpecs;
                            }

                            if (! $dryRun) {
                                // Strictly update ONLY `specs` (and auto-managed `active` when not manually overridden).
                                // Never touch price_egp, is_on_hold, gallery, name_ar, or active_manual_override.
                                $trim->save();

                                if ($activeChanged && $trim->vehicle_id) {
                                    $activeChangedVehicleIds[(int) $trim->vehicle_id] = true;
                                }
                            }
                        }

                        // Backfill vehicles.engine_summary ONLY when currently blank.
                        $vehicle = $trim->vehicle;
                        if (
                            $vehicle !== null
                            && blank($vehicle->engine_summary)
                            && ! isset($backfilledVehicleIds[$vehicle->id])
                        ) {
                            $engineSummary = $this->mapper->buildEngineSummary($rawSpecs);
                            if ($engineSummary !== null) {
                                if (! $dryRun) {
                                    $vehicle->engine_summary = $engineSummary;
                                    $vehicle->save();
                                }
                                $backfilledVehicleIds[$vehicle->id] = true;
                                $stats['engine_summaries_backfilled']++;
                            }
                        }
                    }

                    // Keep vehicles.starting_price_egp accurate when trim active flags changed.
                    if (! $dryRun && ! empty($activeChangedVehicleIds)) {
                        foreach (array_keys($activeChangedVehicleIds) as $vehicleId) {
                            $vehicleToRefresh = Vehicle::find($vehicleId);
                            if ($vehicleToRefresh) {
                                $minOfficialPrice = (int) (Trim::where('vehicle_id', $vehicleToRefresh->id)
                                    ->where('active', true)
                                    ->where('is_on_hold', false)
                                    ->where('price_egp', '>', 0)
                                    ->min('price_egp') ?? 0);

                                $vehicleToRefresh->updateQuietly(['starting_price_egp' => $minOfficialPrice]);
                            }
                        }
                    }
                });
            });
        } finally {
            CatalogEvents::resume();
        }

        if (! $dryRun && ($stats['updated'] > 0 || $stats['active_updated'] > 0 || $stats['engine_summaries_backfilled'] > 0)) {
            CatalogEvents::broadcast('Specs synced');
        }

        return $stats;
    }

    /**
     * Build lookup maps over all active/inactive non-trashed local trims in the rolling window.
     *
     * @param  Collection<int, Trim>  $trims
     * @return array{
     *     byExternalKey: array<string, Trim>,
     *     byLegacyCarId: array<string, Trim>,
     *     byYearAndName: array<string, Trim|false>,
     *     byFullFallback: array<string, Trim|false>,
     *     byBrandYearTrimFallback: array<string, Trim|false>
     * }
     */
    private function buildLookupIndexes(Collection $trims): array
    {
        $byExternalKey = [];
        $byLegacyCarId = [];
        $byYearAndName = [];
        $byFullFallback = [];
        $byBrandYearTrimFallback = [];

        foreach ($trims as $trim) {
            $extKey = trim((string) ($trim->external_trim_key ?? ''));
            if ($extKey !== '') {
                $byExternalKey[$extKey] = $trim;
            }

            $legacyId = trim((string) ($trim->legacy_car_id ?? ''));
            if ($legacyId !== '') {
                $byLegacyCarId[$legacyId] = $trim;
            }

            $vehicle = $trim->vehicle;
            if ($vehicle === null) {
                continue;
            }

            $year = (int) $vehicle->year;
            $brandName = $this->normalizeToken((string) ($vehicle->brand?->name ?? ''));
            $modelName = $this->normalizeToken((string) $vehicle->model);
            $rawNameNorm = $this->normalizeToken((string) $trim->name);
            $strippedTrim = $this->normalizeTrimName((string) $trim->name, $year);

            if ($year > 0 && $rawNameNorm !== '') {
                $this->putUnique($byYearAndName, "{$year}:{$rawNameNorm}", $trim);
            }

            if ($brandName !== '' && $year > 0 && $strippedTrim !== '') {
                if ($modelName !== '') {
                    $this->putUnique($byFullFallback, "{$brandName}|{$modelName}|{$year}|{$strippedTrim}", $trim);
                }
                $this->putUnique($byBrandYearTrimFallback, "{$brandName}|{$year}|{$strippedTrim}", $trim);
            }
        }

        return [
            'byExternalKey' => $byExternalKey,
            'byLegacyCarId' => $byLegacyCarId,
            'byYearAndName' => $byYearAndName,
            'byFullFallback' => $byFullFallback,
            'byBrandYearTrimFallback' => $byBrandYearTrimFallback,
        ];
    }

    /**
     * Match a Consumer Protection System item to a local Trim using deterministic priority.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, array<string, mixed>>  $indexes
     * @return array{0: ?Trim, 1: ?string}
     */
    private function matchTrim(array $item, array $indexes): array
    {
        $sku = trim((string) ($item['sku'] ?? ''));

        // 1. Primary: external_trim_key = "crm:{sku}"
        if ($sku !== '') {
            $crmKey = 'crm:'.$sku;
            if (isset($indexes['byExternalKey'][$crmKey])) {
                return [$indexes['byExternalKey'][$crmKey], 'match_by_crm_key'];
            }

            // 2. Secondary: legacy_car_id = "{sku}"
            if (isset($indexes['byLegacyCarId'][$sku])) {
                return [$indexes['byLegacyCarId'][$sku], 'match_by_legacy_id'];
            }
        }

        $year = isset($item['year']) && is_numeric($item['year']) ? (int) $item['year'] : 0;

        // 3. Tertiary: sales_code
        $salesCode = trim((string) ($item['sales_code'] ?? ''));
        if ($salesCode !== '') {
            $codeNorm = $this->normalizeToken($salesCode);
            $codeKey = 'code:'.$codeNorm;
            if (isset($indexes['byExternalKey'][$codeKey])) {
                return [$indexes['byExternalKey'][$codeKey], 'match_by_sales_code'];
            }

            if ($year > 0) {
                $yearNameKey = "{$year}:{$codeNorm}";
                if (isset($indexes['byYearAndName'][$yearNameKey]) && $indexes['byYearAndName'][$yearNameKey] instanceof Trim) {
                    return [$indexes['byYearAndName'][$yearNameKey], 'match_by_sales_code'];
                }
            }
        }

        // 4. Fallback: normalized (Brand, Model, Year, Trim) with trailing "- Retail {year}" stripped
        $rawBrandName = $item['brand_name'] ?? (is_array($item['brand'] ?? null) ? ($item['brand']['name'] ?? '') : '');
        $rawTrimName = $item['trim'] ?? $item['trims'] ?? '';

        $brandNorm = $this->normalizeToken((string) $rawBrandName);
        $modelNorm = $this->normalizeToken((string) ($item['model'] ?? ''));
        $trimStripped = $this->normalizeTrimName((string) $rawTrimName, $year);

        if ($brandNorm !== '' && $year > 0 && $trimStripped !== '') {
            if ($modelNorm !== '') {
                $fullKey = "{$brandNorm}|{$modelNorm}|{$year}|{$trimStripped}";
                if (isset($indexes['byFullFallback'][$fullKey]) && $indexes['byFullFallback'][$fullKey] instanceof Trim) {
                    return [$indexes['byFullFallback'][$fullKey], 'match_by_fallback_name'];
                }
            }

            $brandYearTrimKey = "{$brandNorm}|{$year}|{$trimStripped}";
            if (
                isset($indexes['byBrandYearTrimFallback'][$brandYearTrimKey])
                && $indexes['byBrandYearTrimFallback'][$brandYearTrimKey] instanceof Trim
            ) {
                return [$indexes['byBrandYearTrimFallback'][$brandYearTrimKey], 'match_by_fallback_name'];
            }
        }

        return [null, null];
    }

    /**
     * Store a value only if unambiguous; mark duplicate keys as false so fallback matching never guesses.
     *
     * @param  array<string, Trim|false>  $map
     */
    private function putUnique(array &$map, string $key, Trim $trim): void
    {
        if (! array_key_exists($key, $map)) {
            $map[$key] = $trim;
        } elseif ($map[$key] instanceof Trim && $map[$key]->id !== $trim->id) {
            $map[$key] = false;
        }
    }

    private function normalizeToken(string $value): string
    {
        return Str::lower(Str::squish($value));
    }

    /**
     * Normalize trim name and strip trailing Sales Portal suffixes like "- Retail 2026" or "2026".
     */
    private function normalizeTrimName(string $name, int $year): string
    {
        $clean = Str::squish($name);
        if ($clean === '') {
            return '';
        }

        // Strip trailing "- Retail 2026", "- Retail", "Retail 2026"
        $clean = (string) preg_replace('/(?:\s*[-–]\s*retail(?:\s+\d{4})?|\s+retail(?:\s+\d{4})?)\s*$/iu', '', $clean);

        // Strip trailing model year if present
        if ($year > 0) {
            $clean = (string) preg_replace('/(?:\s*[-–]\s*|\s+)'.preg_quote((string) $year, '/').'\s*$/u', '', $clean);
        }

        return Str::lower(Str::squish($clean));
    }
}
