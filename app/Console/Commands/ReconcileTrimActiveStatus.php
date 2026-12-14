<?php

namespace App\Console\Commands;

use App\Models\Trim;
use App\Models\Vehicle;
use App\Support\CatalogEvents;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('catalog:reconcile-active {--dry-run : Preview active status changes without writing to the database}')]
#[Description('Reconcile trims.active based on specs presence, respecting manual admin overrides')]
class ReconcileTrimActiveStatus extends Command
{
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $this->info($dryRun
            ? 'Reconciling trim active status based on specs (DRY RUN)...'
            : 'Reconciling trim active status based on specs...');

        $stats = [
            'scanned' => 0,
            'activated' => 0,
            'deactivated' => 0,
            'unchanged' => 0,
            'skipped_manual_override' => 0,
        ];

        $affectedVehicleIds = [];

        CatalogEvents::suppress();
        try {
            Trim::withoutEvents(function () use ($dryRun, &$stats, &$affectedVehicleIds): void {
                Vehicle::withoutEvents(function () use ($dryRun, &$stats, &$affectedVehicleIds): void {
                    Trim::query()
                        ->orderBy('id')
                        ->chunkById(200, function ($trims) use ($dryRun, &$stats, &$affectedVehicleIds): void {
                            foreach ($trims as $trim) {
                                $stats['scanned']++;

                                if ($trim->active_manual_override) {
                                    $stats['skipped_manual_override']++;

                                    continue;
                                }

                                $desiredActive = $trim->hasSpecs();
                                if ((bool) $trim->active === $desiredActive) {
                                    $stats['unchanged']++;

                                    continue;
                                }

                                if ($desiredActive) {
                                    $stats['activated']++;
                                } else {
                                    $stats['deactivated']++;
                                }

                                if (! $dryRun) {
                                    $trim->active = $desiredActive;
                                    $trim->save();

                                    if ($trim->vehicle_id) {
                                        $affectedVehicleIds[(int) $trim->vehicle_id] = true;
                                    }
                                }
                            }
                        });

                    if (! $dryRun && ! empty($affectedVehicleIds)) {
                        foreach (array_keys($affectedVehicleIds) as $vehicleId) {
                            $vehicle = Vehicle::find($vehicleId);
                            if ($vehicle) {
                                $minOfficialPrice = (int) (Trim::where('vehicle_id', $vehicle->id)
                                    ->where('active', true)
                                    ->where('is_on_hold', false)
                                    ->where('price_egp', '>', 0)
                                    ->min('price_egp') ?? 0);

                                $vehicle->updateQuietly(['starting_price_egp' => $minOfficialPrice]);
                            }
                        }
                    }
                });
            });
        } finally {
            CatalogEvents::resume();
        }

        if (! $dryRun && ($stats['activated'] > 0 || $stats['deactivated'] > 0)) {
            CatalogEvents::broadcast('Trim active status reconciled');
        }

        $this->line(sprintf(
            'Summary: scanned=%d, activated=%d, deactivated=%d, unchanged=%d, skipped_manual_override=%d',
            $stats['scanned'],
            $stats['activated'],
            $stats['deactivated'],
            $stats['unchanged'],
            $stats['skipped_manual_override'],
        ));

        return self::SUCCESS;
    }
}
