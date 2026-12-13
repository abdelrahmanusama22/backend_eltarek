<?php

namespace App\Filament\Imports;

use App\Models\Brand;
use App\Models\Trim;
use App\Models\Vehicle;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Str;

class TrimImporter extends Importer
{
    protected static ?string $model = Trim::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('id')
                ->label('ID')
                ->numeric()
                ->rules(['integer']),

            // Non-database / Related fields (Ignored on Trim save)
            ImportColumn::make('vehicle_brand_name')
                ->label('Brand')
                ->fillRecordUsing(fn () => null),
            ImportColumn::make('vehicle_model')
                ->label('Model')
                ->fillRecordUsing(fn () => null),
            ImportColumn::make('year')
                ->label('Year')
                ->fillRecordUsing(fn () => null), // Handled in afterSave
            ImportColumn::make('legacy_car_id')
                ->label('Legacy Car ID')
                ->castStateUsing(fn (?string $state): ?string => filled($state) ? trim($state) : null),
            ImportColumn::make('executive_price')
                ->label('Executive Price EGP')
                ->fillRecordUsing(fn () => null), // Deprecated — official price only
            ImportColumn::make('category')
                ->label('Category')
                ->fillRecordUsing(fn () => null), // Handled in afterSave
            ImportColumn::make('vehicle_engine_summary')
                ->label('Engine Summary')
                ->fillRecordUsing(fn () => null),

            // Actual Database fields
            ImportColumn::make('name')
                ->label('Trim Name')
                ->requiredMapping()
                ->castStateUsing(fn (?string $state): string => Str::squish((string) $state))
                ->rules(['required', 'max:255']),
            ImportColumn::make('name_ar')
                ->label('Trim Name AR')
                ->castStateUsing(fn (?string $state): string => Str::squish((string) $state)),
            ImportColumn::make('price_egp')
                ->label('Official Price EGP')
                ->numeric()
                ->castStateUsing(fn (?string $state): int => (int) $state),
            ImportColumn::make('markup_percentage')
                ->label('Markup %')
                ->fillRecordUsing(fn (Trim $record): float => $record->markup_percentage = 0.0),
            ImportColumn::make('total_price')
                ->label('Total Price EGP')
                ->numeric()
                ->rules(['integer', 'nullable']),
            ImportColumn::make('booking_deposit')
                ->label('Booking Deposit')
                ->numeric()
                ->rules(['integer', 'nullable']),
            ImportColumn::make('zero_interest_price')
                ->label('Zero Interest Price')
                ->numeric()
                ->rules(['integer', 'nullable']),
            ImportColumn::make('price_9pct')
                ->label('Install Price 9%')
                ->numeric()
                ->rules(['integer', 'nullable']),
            ImportColumn::make('is_on_hold')
                ->label('Hold Status')
                ->boolean()
                ->castStateUsing(fn (?string $state): bool => filter_var($state, FILTER_VALIDATE_BOOLEAN)),
            ImportColumn::make('colors')
                ->label('Colors')
                ->castStateUsing(fn (?string $state): ?string => filled($state) ? Str::squish($state) : null),
            ImportColumn::make('financing_notes')
                ->label('Financing Notes'),
            ImportColumn::make('is_most_popular')
                ->label('Most Popular')
                ->boolean()
                ->castStateUsing(fn (?string $state): bool => filter_var($state, FILTER_VALIDATE_BOOLEAN)),
            ImportColumn::make('active')
                ->label('Active')
                ->boolean()
                ->castStateUsing(fn (?string $state): bool => filter_var($state, FILTER_VALIDATE_BOOLEAN)),
            ImportColumn::make('subtitle')
                ->label('Subtitle')
                ->castStateUsing(fn (?string $state): string => (string) $state),
            ImportColumn::make('has_360_view')
                ->label('Has 360 View')
                ->boolean()
                ->castStateUsing(fn (?string $state): bool => filter_var($state, FILTER_VALIDATE_BOOLEAN)),
            ImportColumn::make('specs')
                ->label('Specifications')
                ->fillRecordUsing(function (Trim $record, ?string $state): void {
                    if (filled($state)) {
                        $record->specs = json_decode($state, true) ?? [];
                    }
                }),
            ImportColumn::make('highlights')
                ->label('Highlights')
                ->fillRecordUsing(function (Trim $record, ?string $state): void {
                    if (filled($state)) {
                        $record->highlights = json_decode($state, true) ?? [];
                    }
                }),
            ImportColumn::make('metrics')
                ->label('Metrics')
                ->fillRecordUsing(function (Trim $record, ?string $state): void {
                    if (filled($state)) {
                        $record->metrics = json_decode($state, true) ?? [];
                    }
                }),
        ];
    }

    public function resolveRecord(): ?Trim
    {
        $brandName = Str::squish((string) ($this->data['vehicle_brand_name'] ?? ''));
        $modelName = Str::squish((string) ($this->data['vehicle_model'] ?? ''));
        $year = $this->data['year'] ?? null;
        $trimName = Str::squish((string) ($this->data['name'] ?? ''));
        $legacyCarId = trim((string) ($this->data['legacy_car_id'] ?? ''));

        // Fallback: If ID is provided, look it up directly (including soft-deleted).
        if (! empty($this->data['id'])) {
            $byId = Trim::withTrashed()->find($this->data['id']);
            if ($byId) {
                if ($byId->trashed()) {
                    $byId->restore();
                }

                return $byId;
            }

            return new Trim;
        }

        // If basic relationships are missing, fallback to new Trim and let validation fail.
        if ($brandName === '' || $modelName === '' || $trimName === '') {
            return new Trim;
        }

        // 1. Safely resolve or create the Brand (withTrashed + normalized)
        $brand = Brand::withTrashed()
            ->whereRaw('LOWER(TRIM(name)) = ?', [Str::lower($brandName)])
            ->first();

        if (! $brand) {
            $brand = Brand::create([
                'name' => $brandName,
                'name_ar' => '',
                'active' => true,
            ]);
        } elseif ($brand->trashed()) {
            $brand->restore();
        }

        // 2. Safely resolve or create the Vehicle (withTrashed + normalized)
        $vehicle = Vehicle::withTrashed()
            ->where('brand_id', $brand->id)
            ->where('year', $year)
            ->whereRaw('LOWER(TRIM(model)) = ?', [Str::lower($modelName)])
            ->first();

        if (! $vehicle) {
            $vehicle = Vehicle::create([
                'brand_id' => $brand->id,
                'model' => $modelName,
                'model_ar' => '',
                'year' => $year,
                'category' => $this->data['category'] ?? 'Other',
                'engine_summary' => $this->data['vehicle_engine_summary'] ?? '',
                'active' => true,
                'starting_price_egp' => 0,
            ]);
        } elseif ($vehicle->trashed()) {
            $vehicle->restore();
        }

        // 3. Resolve or create Trim (withTrashed + legacy_car_id / normalized name)
        $trim = null;
        if ($legacyCarId !== '') {
            $trim = Trim::withTrashed()->where('legacy_car_id', $legacyCarId)->first();
        }

        if (! $trim) {
            $targetNormalizedName = Str::lower($trimName);
            $trim = Trim::withTrashed()
                ->where('vehicle_id', $vehicle->id)
                ->get()
                ->first(static fn (Trim $candidate): bool => Str::lower(Str::squish((string) $candidate->name)) === $targetNormalizedName);
        }

        if ($trim) {
            if ($trim->trashed()) {
                $trim->restore();
            }

            return $trim;
        }

        return new Trim([
            'vehicle_id' => $vehicle->id,
            'name' => $trimName,
            'markup_percentage' => 0.0,
        ]);
    }

    protected function afterSave(): void
    {
        $vehicle = $this->record->vehicle;

        if ($vehicle) {
            $vehicleUpdates = [];

            if (isset($this->data['category']) && filled($this->data['category'])) {
                $vehicleUpdates['category'] = $this->data['category'];
            }

            if (isset($this->data['year']) && filled($this->data['year'])) {
                $vehicleUpdates['year'] = $this->data['year'];
            }

            if (isset($this->data['vehicle_engine_summary']) && filled($this->data['vehicle_engine_summary'])) {
                $vehicleUpdates['engine_summary'] = $this->data['vehicle_engine_summary'];
            }

            if (! empty($vehicleUpdates)) {
                $vehicle->update($vehicleUpdates);
            }
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Your trim import has completed and '.number_format($import->successful_rows).' '.str('row')->plural($import->successful_rows).' imported.';

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' '.number_format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to import.';
        }

        return $body;
    }
}
