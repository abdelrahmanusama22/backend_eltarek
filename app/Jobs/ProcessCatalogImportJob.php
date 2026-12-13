<?php

namespace App\Jobs;

use App\Models\Brand;
use App\Models\CatalogImportRun;
use App\Models\Trim;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\CatalogEvents;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;

class ProcessCatalogImportJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 600; // 10 minutes

    public int $tries = 3;

    public array $backoff = [30, 120];

    public int $uniqueFor = 900;

    public function __construct(
        public string $filePath,
        public array $selectedColumns,
        public int $userId,
        public int $runId,
    ) {}

    public function uniqueId(): string
    {
        return hash('sha256', $this->filePath);
    }

    public function handle(): void
    {
        $reader = new Reader;
        $reader->open($this->filePath);

        $importedCount = 0;
        $newVehiclesCount = 0;
        $newTrimsCount = 0;
        $rejectedCount = 0;
        $rejected = [];
        CatalogImportRun::whereKey($this->runId)->update(['status' => 'processing', 'started_at' => now()]);

        CatalogEvents::suppress();
        try {
            DB::transaction(function () use ($reader, &$importedCount, &$newVehiclesCount, &$newTrimsCount, &$rejectedCount, &$rejected): void {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $sheetName = $sheet->getName();

                    // Skip non-catalog sheets
                    if (in_array(strtolower($sheetName), ['settings', 'duplicate', 'edit', 'up - 5 %'])) {
                        continue;
                    }

                    $header = [];
                    $foundHeader = false;

                    foreach ($sheet->getRowIterator() as $row) {
                        $cells = $row->toArray();

                        if (! $foundHeader) {
                            $normalizedCells = array_map(fn ($val) => trim(strtolower((string) $val)), $cells);
                            if (in_array('brand', $normalizedCells) && in_array('model', $normalizedCells)) {
                                $header = $normalizedCells;
                                $foundHeader = true;
                            }

                            continue;
                        }

                        $rowData = [];
                        foreach ($header as $index => $colName) {
                            if ($colName && isset($cells[$index])) {
                                $rowData[$colName] = $cells[$index];
                            }
                        }

                        $brandName = Str::squish((string) ($rowData['brand'] ?? ''));
                        $modelName = Str::squish((string) ($rowData['model'] ?? ''));
                        $yearRaw = trim((string) ($rowData['year'] ?? ''));

                        $year = (int) preg_replace('/[^0-9]/', '', $yearRaw);
                        if ($year < 1990 || $year > 2050) {
                            $rejectedCount++;
                            if (count($rejected) < 100) {
                                $rejected[] = ['sheet' => $sheetName, 'reason' => 'Invalid year', 'row' => $cells];
                            }

                            continue;
                        }

                        if (! $brandName || ! $modelName || in_array(strtoupper($brandName), ['YES', 'NO', 'BRAND']) || in_array(strtoupper($modelName), ['YES', 'NO', 'MODEL'])) {
                            $rejectedCount++;
                            if (count($rejected) < 100) {
                                $rejected[] = ['sheet' => $sheetName, 'reason' => 'Missing/invalid brand or model', 'row' => $cells];
                            }

                            continue;
                        }

                        // Trim Name could be in 'category' or 'trim' or derived from 'model sales code'
                        $trimName = Str::squish((string) ($rowData['category'] ?? $rowData['trim'] ?? ''));
                        if (! $trimName) {
                            $salesCode = Str::squish((string) ($rowData['model sales code'] ?? ''));
                            if ($salesCode) {
                                $trimName = trim(str_replace([$brandName, $modelName, (string) $year, '- retail', '- Retail', 'Retail'], '', $salesCode));
                                $trimName = Str::squish(trim($trimName, ' -'));
                            }
                        }

                        if (! $trimName) {
                            $trimName = 'Standard';
                        }

                        // 1. Upsert Brand (withTrashed + normalized)
                        $brand = Brand::withTrashed()
                            ->whereRaw('LOWER(TRIM(name)) = ?', [Str::lower($brandName)])
                            ->first();

                        if (! $brand) {
                            $brand = Brand::create([
                                'name' => $brandName,
                                'name_ar' => '',
                                'active' => true,
                                'sort' => 0,
                            ]);
                        } elseif ($brand->trashed()) {
                            $brand->restore();
                        }

                        // 2. Upsert Vehicle (withTrashed + normalized)
                        $vehicle = Vehicle::withTrashed()
                            ->where('brand_id', $brand->id)
                            ->where('year', $year)
                            ->whereRaw('LOWER(TRIM(model)) = ?', [Str::lower($modelName)])
                            ->first();

                        if (! $vehicle) {
                            $vehicle = Vehicle::create([
                                'brand_id' => $brand->id,
                                'model' => $modelName,
                                'year' => $year,
                                'model_ar' => '',
                                'category' => 'Other',
                                'active' => true,
                                'sort' => 0,
                                'starting_price_egp' => 0,
                            ]);
                            $newVehiclesCount++;
                        } elseif ($vehicle->trashed()) {
                            $vehicle->restore();
                        }

                        // 3. Upsert Trim (official price only — markup disabled)
                        $trimData = [
                            'active' => true,
                            'markup_percentage' => 0.0,
                        ];

                        $carId = trim((string) ($rowData['car id'] ?? ''));
                        if ($carId !== '') {
                            $trimData['legacy_car_id'] = $carId;
                        }

                        // Pricing
                        if (in_array('price_egp', $this->selectedColumns)) {
                            $officialPrice = $rowData['official price'] ?? $rowData['السعر الرسمى'] ?? 0;
                            $trimData['price_egp'] = (int) preg_replace('/[^0-9]/', '', (string) $officialPrice);
                        }

                        if (in_array('total_price', $this->selectedColumns)) {
                            $total = $rowData['total price'] ?? $rowData['اجمالى السعر'] ?? 0;
                            $trimData['total_price'] = (int) preg_replace('/[^0-9]/', '', (string) $total);
                        }

                        if (in_array('booking_deposit', $this->selectedColumns)) {
                            $deposit = $rowData['booking deposit'] ?? $rowData['مقدم الحجز'] ?? 0;
                            $trimData['booking_deposit'] = (int) preg_replace('/[^0-9]/', '', (string) $deposit);
                        }

                        if (in_array('is_on_hold', $this->selectedColumns)) {
                            $holdVal = strtolower(trim((string) ($rowData['hold'] ?? 'no')));
                            $trimData['is_on_hold'] = ($holdVal === 'yes' || $holdVal === 'true' || $holdVal === '1');
                        }

                        if (in_array('colors', $this->selectedColumns)) {
                            $trimData['colors'] = trim((string) ($rowData['colors'] ?? $rowData['الوان متاحة'] ?? ''));
                        }

                        if (in_array('financing_notes', $this->selectedColumns)) {
                            $trimData['financing_notes'] = trim((string) ($rowData['financing notes'] ?? $rowData['معلومات اضافية'] ?? ''));
                        }

                        if (in_array('zero_interest_price', $this->selectedColumns)) {
                            $zero = $rowData['zero interest price'] ?? $rowData['عرض زيرو فائدة'] ?? 0;
                            $trimData['zero_interest_price'] = (int) preg_replace('/[^0-9]/', '', (string) $zero);
                        }

                        if (in_array('price_9pct', $this->selectedColumns)) {
                            $p9 = $rowData['install price 9%'] ?? $rowData['سعر السيارة قسط 9%'] ?? 0;
                            $trimData['price_9pct'] = (int) preg_replace('/[^0-9]/', '', (string) $p9);
                        }

                        $existingTrim = null;
                        if ($carId !== '') {
                            $existingTrim = Trim::withTrashed()->where('legacy_car_id', $carId)->first();
                        }
                        if (! $existingTrim) {
                            $targetNormalizedName = Str::lower($trimName);
                            $existingTrim = Trim::withTrashed()
                                ->where('vehicle_id', $vehicle->id)
                                ->get()
                                ->first(static fn (Trim $candidate): bool => Str::lower(Str::squish((string) $candidate->name)) === $targetNormalizedName);
                        }

                        if ($existingTrim) {
                            if ($existingTrim->trashed()) {
                                $existingTrim->restore();
                            }
                            $existingTrim->update($trimData);
                        } else {
                            $trimData['name_ar'] = '';
                            $trimData['highlights'] = [];
                            $trimData['specs'] = [
                                'tech' => ['engine' => '', 'hp' => '', 'transmission' => ''],
                                'safety' => ['airbags' => '', 'abs_ebd' => ''],
                                'interior' => ['seats_material' => '', 'screen_size' => ''],
                                'exterior' => ['wheels_size' => '', 'sunroof' => ''],
                            ];
                            $trimData['metrics'] = [
                                'hp' => ['display' => '', 'score' => 0],
                                'accel' => ['display' => '', 'score' => 0],
                                'speed' => ['display' => '', 'score' => 0],
                            ];
                            $trimData['gallery'] = [];
                            $trimData['price_egp'] = $trimData['price_egp'] ?? 0;

                            Trim::create(array_merge([
                                'vehicle_id' => $vehicle->id,
                                'name' => $trimName,
                            ], $trimData));

                            $newTrimsCount++;
                        }

                        $importedCount++;
                    }
                }
            }, 3);
        } finally {
            $reader->close();
            CatalogEvents::resume();
        }

        $user = User::find($this->userId);
        if ($user) {
            Notification::make()
                ->title('Catalog Import Completed')
                ->body("Successfully imported/updated {$importedCount} trims.")
                ->success()
                ->sendToDatabase($user);
        }

        if ($newVehiclesCount > 0 || $newTrimsCount > 0) {
            $admins = User::where('is_admin', true)->get();
            foreach ($admins as $admin) {
                Notification::make()
                    ->title('New Vehicles Synced!')
                    ->body("{$newTrimsCount} new trims and {$newVehiclesCount} new vehicles were automatically added from the Old System. Please update their specs and images.")
                    ->warning()
                    ->sendToDatabase($admin);
            }
        }

        $this->cleanupFile();
        CatalogEvents::broadcast('Catalog import completed');
        CatalogImportRun::whereKey($this->runId)->update([
            'status' => 'completed',
            'processed_rows' => $importedCount,
            'rejected_rows' => $rejectedCount,
            'new_vehicles' => $newVehiclesCount,
            'new_trims' => $newTrimsCount,
            'errors' => $rejected,
            'finished_at' => now(),
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        CatalogImportRun::whereKey($this->runId)->update([
            'status' => 'failed',
            'errors' => [['reason' => $exception->getMessage()]],
            'finished_at' => now(),
        ]);
        $this->cleanupFile();
        $user = User::find($this->userId);
        if ($user) {
            Notification::make()
                ->title('Catalog Import Failed')
                ->body('The catalog file could not be imported. Please validate it and try again.')
                ->danger()
                ->sendToDatabase($user);
        }
    }

    private function cleanupFile(): void
    {
        if (is_file($this->filePath)) {
            @unlink($this->filePath);
        }
    }
}
