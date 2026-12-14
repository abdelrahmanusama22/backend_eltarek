<?php

namespace App\Console\Commands;

use App\Models\Trim;
use App\Models\Vehicle;
use App\Services\CatalogYearWindowPruner;
use App\Services\ConsumerProtectionSpecsMapper;
use App\Support\CatalogEvents;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

#[Signature('catalog:sync-specs {--dry-run : Preview matched and updated specs without writing to the database}')]
#[Description('Sync vehicle and trim specifications from Consumer Protection System')]
class SyncConsumerProtectionSpecs extends Command
{
    public function handle(ConsumerProtectionSpecsMapper $mapper): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $this->info($dryRun
            ? 'Starting specs sync from Consumer Protection System (DRY RUN)...'
            : 'Starting specs sync from Consumer Protection System...');

        $url = trim((string) config('services.specs_sync.url', ''));
        $token = trim((string) config('services.specs_sync.token', ''));
        $yearWindow = CatalogYearWindowPruner::window();
        $minYear = $yearWindow['min'];
        $maxYear = $yearWindow['max'];

        if ($url === '') {
            Log::error('Specs sync aborted: services.specs_sync.url is not configured.');
            $this->error('Specs sync URL is not configured (set SPECS_SYNC_URL in .env).');

            return self::FAILURE;
        }

        try {
            $request = Http::timeout(60)->acceptJson()->retry(2, 500, throw: false);
            if ($token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->get($url, [
                'year_from' => $minYear,
                'year_to' => $maxYear,
            ]);

            if (! $response->successful()) {
                Log::error('Specs sync failed to fetch data from Consumer Protection System.', [
                    'url' => $url,
                    'status' => $response->status(),
                    'body' => Str::limit($response->body(), 500),
                ]);
                $this->error('Failed to fetch specs data. HTTP Status: '.$response->status());

                return self::FAILURE;
            }

            $data = $response->json('data');

            if (! is_array($data) || empty($data)) {
                Log::warning('Specs sync received empty data payload.', ['url' => $url]);
                $this->warn('No specification records found to sync.');

                return self::SUCCESS;
            }

            // Preload all non-trashed trims with their vehicle & brand for deterministic, N+1-free matching.
            $trims = Trim::with('vehicle.brand')->get();
            $indexes = $this->buildLookupIndexes($trims);

            $stats = [
                'fetched' => count($data),
                'matched' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'unmatched' => 0,
                'skipped_empty_specs' => 0,
                'engine_summaries_backfilled' => 0,
                'match_by_crm_key' => 0,
                'match_by_legacy_id' => 0,
                'match_by_sales_code' => 0,
                'match_by_fallback_name' => 0,
            ];

            $backfilledVehicleIds = [];

            CatalogEvents::suppress();
            try {
                Trim::withoutEvents(function () use ($data, $indexes, $mapper, $dryRun, &$stats, &$backfilledVehicleIds): void {
                    Vehicle::withoutEvents(function () use ($data, $indexes, $mapper, $dryRun, &$stats, &$backfilledVehicleIds): void {
                        foreach ($data as $item) {
                            if (! is_array($item)) {
                                continue;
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

                            $rawSpecs = is_array($item['specs'] ?? null) ? $item['specs'] : [];
                            $existingSpecs = is_array($trim->specs) ? $trim->specs : [];
                            $mappedSpecs = $mapper->map($rawSpecs, $existingSpecs);

                            if ($mappedSpecs === null) {
                                $stats['skipped_empty_specs']++;
                            } elseif ($mappedSpecs === $existingSpecs) {
                                $stats['unchanged']++;
                            } else {
                                if (! $dryRun) {
                                    // Strictly update ONLY `specs` — never touch pricing, active, is_on_hold, gallery, or name_ar.
                                    $trim->specs = $mappedSpecs;
                                    $trim->save();
                                } else {
                                    // Keep in-memory state consistent if multiple source rows point to the same trim during dry-run.
                                    $trim->specs = $mappedSpecs;
                                }
                                $stats['updated']++;
                            }

                            // Backfill vehicles.engine_summary ONLY when currently blank.
                            $vehicle = $trim->vehicle;
                            if (
                                $vehicle !== null
                                && blank($vehicle->engine_summary)
                                && ! isset($backfilledVehicleIds[$vehicle->id])
                            ) {
                                $engineSummary = $mapper->buildEngineSummary($rawSpecs);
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
                    });
                });
            } finally {
                CatalogEvents::resume();
            }

            if (! $dryRun && ($stats['updated'] > 0 || $stats['engine_summaries_backfilled'] > 0)) {
                CatalogEvents::broadcast('Specs synced from Consumer Protection System');
            }

            $this->info($dryRun
                ? 'Specs sync dry-run completed (no database changes written).'
                : 'Specs sync completed successfully.');

            $this->line(sprintf(
                'Summary: window=%d-%d, fetched=%d, matched=%d (crm_key=%d, legacy_id=%d, sales_code=%d, fallback=%d), updated=%d, unchanged=%d, unmatched=%d, skipped_empty_specs=%d, engine_summaries_backfilled=%d',
                $minYear,
                $maxYear,
                $stats['fetched'],
                $stats['matched'],
                $stats['match_by_crm_key'],
                $stats['match_by_legacy_id'],
                $stats['match_by_sales_code'],
                $stats['match_by_fallback_name'],
                $stats['updated'],
                $stats['unchanged'],
                $stats['unmatched'],
                $stats['skipped_empty_specs'],
                $stats['engine_summaries_backfilled'],
            ));

            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('Specs sync encountered an unhandled exception: '.$e->getMessage(), [
                'url' => $url,
                'exception' => $e,
            ]);
            $this->error('An error occurred during specs sync: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Build lookup maps over all active/inactive non-trashed local trims.
     *
     * @param  \Illuminate\Support\Collection<int, Trim>  $trims
     * @return array{
     *     byExternalKey: array<string, Trim>,
     *     byLegacyCarId: array<string, Trim>,
     *     byYearAndName: array<string, Trim|false>,
     *     byFullFallback: array<string, Trim|false>,
     *     byBrandYearTrimFallback: array<string, Trim|false>
     * }
     */
    private function buildLookupIndexes($trims): array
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
        $brandNorm = $this->normalizeToken((string) ($item['brand_name'] ?? ''));
        $modelNorm = $this->normalizeToken((string) ($item['model'] ?? ''));
        $trimStripped = $this->normalizeTrimName((string) ($item['trim'] ?? ''), $year);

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
