<?php

namespace App\Console\Commands;

use App\Services\CatalogYearWindowPruner;
use App\Services\SpecsSyncProcessor;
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
    public function handle(SpecsSyncProcessor $processor): int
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

            $stats = $processor->process($data, $dryRun);

            $this->info($dryRun
                ? 'Specs sync dry-run completed (no database changes written).'
                : 'Specs sync completed successfully.');

            $this->line(sprintf(
                'Summary: window=%d-%d, fetched=%d, matched=%d (crm_key=%d, legacy_id=%d, sales_code=%d, fallback=%d), updated=%d, unchanged=%d, unmatched=%d, skipped_empty_specs=%d, engine_summaries_backfilled=%d',
                $stats['window']['min'],
                $stats['window']['max'],
                $stats['received'],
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
}
