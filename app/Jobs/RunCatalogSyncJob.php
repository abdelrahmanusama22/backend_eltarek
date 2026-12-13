<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RunCatalogSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public function handle(): void
    {
        Cache::lock('catalog:sync', 900)->block(5, function (): void {
            $exitCode = Artisan::call('catalog:sync');

            if ($exitCode !== Command::SUCCESS) {
                $output = trim(Artisan::output());
                Log::error('RunCatalogSyncJob failed: catalog:sync returned non-zero exit code.', [
                    'exit_code' => $exitCode,
                    'output' => $output,
                ]);

                throw new RuntimeException("catalog:sync failed with exit code {$exitCode}".($output !== '' ? ": {$output}" : ''));
            }
        });
    }
}
