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
                ->guess(['id', 'trim id'])
                ->castStateUsing(static fn (mixed $state): ?int => self::parseNullableInt($state))
                ->rules(['nullable', 'integer'])
                ->fillRecordUsing(static fn () => null),

            // Related / Vehicle fields (resolved in resolveRecord & afterSave)
            ImportColumn::make('vehicle_brand_name')
                ->label('Brand')
                ->guess(['brand', 'brand name', 'vehicle_brand_name'])
                ->castStateUsing(static fn (mixed $state): ?string => self::parseNullableSquishedString($state))
                ->fillRecordUsing(static fn () => null),
            ImportColumn::make('vehicle_model')
                ->label('Model')
                ->guess(['model', 'model name', 'vehicle_model'])
                ->castStateUsing(static fn (mixed $state): ?string => self::parseNullableSquishedString($state))
                ->fillRecordUsing(static fn () => null),
            ImportColumn::make('year')
                ->label('Year')
                ->guess(['year', 'model year'])
                ->castStateUsing(static fn (mixed $state): ?int => self::parseNullableInt($state))
                ->rules(['nullable', 'integer', 'min:1990', 'max:2099'])
                ->fillRecordUsing(static fn () => null),
            ImportColumn::make('external_trim_key')
                ->label('External Trim Key')
                ->guess(['external trim key', 'external_trim_key'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?string => filled($state) ? trim((string) $state) : null),
            ImportColumn::make('legacy_car_id')
                ->label('Legacy Car ID')
                ->guess(['legacy car id', 'legacy_car_id', 'crm id', 'crm_id', 'car id'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?string => filled($state) ? trim((string) $state) : null),
            ImportColumn::make('category')
                ->label('Category')
                ->guess(['category', 'vehicle category'])
                ->castStateUsing(static fn (mixed $state): ?string => self::parseNullableSquishedString($state))
                ->fillRecordUsing(static fn () => null),
            ImportColumn::make('vehicle_engine_summary')
                ->label('Engine Summary')
                ->guess(['engine summary', 'vehicle_engine_summary'])
                ->castStateUsing(static fn (mixed $state): ?string => self::parseNullableSquishedString($state))
                ->fillRecordUsing(static fn () => null),

            // Actual Trim database fields
            ImportColumn::make('name')
                ->label('Trim Name')
                ->guess(['trim name', 'trim', 'name'])
                ->requiredMapping()
                ->castStateUsing(static fn (mixed $state): string => Str::squish((string) $state))
                ->rules(['required', 'max:255']),
            ImportColumn::make('name_ar')
                ->label('Trim Name AR')
                ->guess(['trim name ar', 'name_ar', 'name ar'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?string => self::parseNullableSquishedString($state)),
            ImportColumn::make('price_egp')
                ->label('Official Price EGP')
                ->guess(['official price egp', 'official price', 'price_egp', 'price'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?int => self::parseNullableInt($state))
                ->rules(['nullable', 'integer', 'min:0']),
            ImportColumn::make('total_price')
                ->label('Total Price EGP')
                ->guess(['total price egp', 'total price', 'total_price'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?int => self::parseNullableInt($state))
                ->rules(['nullable', 'integer', 'min:0']),
            ImportColumn::make('booking_deposit')
                ->label('Booking Deposit')
                ->guess(['booking deposit', 'booking_deposit'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?int => self::parseNullableInt($state))
                ->rules(['nullable', 'integer', 'min:0']),
            ImportColumn::make('zero_interest_price')
                ->label('Zero Interest Price')
                ->guess(['zero interest price', 'zero_interest_price'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?int => self::parseNullableInt($state))
                ->rules(['nullable', 'integer', 'min:0']),
            ImportColumn::make('price_9pct')
                ->label('Install Price 9%')
                ->guess(['install price 9%', 'price_9pct'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?int => self::parseNullableInt($state))
                ->rules(['nullable', 'integer', 'min:0']),
            ImportColumn::make('is_on_hold')
                ->label('Hold Status')
                ->guess(['hold status', 'hold', 'is_on_hold'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?bool => self::parseNullableBool($state))
                ->rules(['nullable', 'boolean']),
            ImportColumn::make('colors')
                ->label('Colors')
                ->guess(['colors', 'available colors'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?string => self::parseNullableSquishedString($state)),
            ImportColumn::make('financing_notes')
                ->label('Financing Notes')
                ->guess(['financing notes', 'financing_notes'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?string => filled($state) ? trim((string) $state) : null),
            ImportColumn::make('is_most_popular')
                ->label('Most Popular')
                ->guess(['most popular', 'is_most_popular'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?bool => self::parseNullableBool($state))
                ->rules(['nullable', 'boolean']),
            ImportColumn::make('active')
                ->label('Active')
                ->guess(['active', 'is_active'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?bool => self::parseNullableBool($state))
                ->rules(['nullable', 'boolean']),
            ImportColumn::make('subtitle')
                ->label('Subtitle')
                ->guess(['subtitle'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?string => self::parseNullableSquishedString($state)),
            ImportColumn::make('has_360_view')
                ->label('Has 360 View')
                ->guess(['has 360 view', 'has_360_view'])
                ->ignoreBlankState()
                ->castStateUsing(static fn (mixed $state): ?bool => self::parseNullableBool($state))
                ->rules(['nullable', 'boolean']),
            ImportColumn::make('specs')
                ->label('Specifications')
                ->guess(['specifications', 'specs'])
                ->ignoreBlankState()
                ->fillRecordUsing(static function (Trim $record, mixed $state): void {
                    $decoded = self::decodeNonEmptyJsonArray($state);
                    if ($decoded !== null) {
                        $record->specs = $decoded;
                    }
                }),
            ImportColumn::make('highlights')
                ->label('Highlights')
                ->guess(['highlights'])
                ->ignoreBlankState()
                ->fillRecordUsing(static function (Trim $record, mixed $state): void {
                    $decoded = self::decodeNonEmptyJsonArray($state);
                    if ($decoded !== null) {
                        $record->highlights = $decoded;
                    }
                }),
            ImportColumn::make('metrics')
                ->label('Metrics')
                ->guess(['metrics'])
                ->ignoreBlankState()
                ->fillRecordUsing(static function (Trim $record, mixed $state): void {
                    $decoded = self::decodeNonEmptyJsonArray($state);
                    if ($decoded !== null) {
                        $record->metrics = $decoded;
                    }
                }),
        ];
    }

    public function resolveRecord(): ?Trim
    {
        $id = $this->data['id'] ?? null;
        $externalTrimKey = filled($this->data['external_trim_key'] ?? null)
            ? trim((string) $this->data['external_trim_key'])
            : '';
        $legacyCarId = filled($this->data['legacy_car_id'] ?? null)
            ? trim((string) $this->data['legacy_car_id'])
            : '';
        $brandName = Str::squish((string) ($this->data['vehicle_brand_name'] ?? ''));
        $modelName = Str::squish((string) ($this->data['vehicle_model'] ?? ''));
        $year = self::parseNullableInt($this->data['year'] ?? null);
        $trimName = Str::squish((string) ($this->data['name'] ?? ''));

        // 1. Direct ID lookup (if present in local DB)
        if (is_int($id) && $id > 0) {
            $byId = Trim::withTrashed()->find($id);
            if ($byId) {
                if ($byId->trashed()) {
                    $byId->restore();
                }

                return $byId;
            }
        }

        // 2. Match by external_trim_key (canonical Sales Portal key)
        if ($externalTrimKey !== '') {
            $byExternalKey = Trim::withTrashed()->where('external_trim_key', $externalTrimKey)->first();
            if ($byExternalKey) {
                if ($byExternalKey->trashed()) {
                    $byExternalKey->restore();
                }

                return $byExternalKey;
            }
        }

        // 3. Match by legacy_car_id (CRM ID)
        if ($legacyCarId !== '') {
            $byLegacyId = Trim::withTrashed()->where('legacy_car_id', $legacyCarId)->first();
            if ($byLegacyId) {
                if ($byLegacyId->trashed()) {
                    $byLegacyId->restore();
                }

                return $byLegacyId;
            }
        }

        // 4. Resolve Brand -> Vehicle -> normalized Trim name
        if ($brandName === '' || $modelName === '' || $trimName === '' || $year === null) {
            return null;
        }

        $targetBrand = Str::lower($brandName);
        $brand = Brand::withTrashed()
            ->get()
            ->first(static fn (Brand $candidate): bool => Str::lower(Str::squish((string) $candidate->name)) === $targetBrand);

        if (! $brand) {
            $brand = Brand::create([
                'name' => $brandName,
                'name_ar' => '',
                'active' => true,
            ]);
        } elseif ($brand->trashed()) {
            $brand->restore();
        }

        $targetModel = Str::lower($modelName);
        $vehicle = Vehicle::withTrashed()
            ->where('brand_id', $brand->id)
            ->where('year', $year)
            ->get()
            ->first(static fn (Vehicle $candidate): bool => Str::lower(Str::squish((string) $candidate->model)) === $targetModel);

        if (! $vehicle) {
            $vehicle = Vehicle::create([
                'brand_id' => $brand->id,
                'model' => $modelName,
                'model_ar' => '',
                'year' => $year,
                'category' => filled($this->data['category'] ?? null) ? (string) $this->data['category'] : 'Other',
                'engine_summary' => filled($this->data['vehicle_engine_summary'] ?? null) ? (string) $this->data['vehicle_engine_summary'] : '',
                'active' => true,
                'starting_price_egp' => 0,
            ]);
        } elseif ($vehicle->trashed()) {
            $vehicle->restore();
        }

        $targetTrim = Str::lower($trimName);
        $trim = Trim::withTrashed()
            ->where('vehicle_id', $vehicle->id)
            ->get()
            ->first(static fn (Trim $candidate): bool => Str::lower(Str::squish((string) $candidate->name)) === $targetTrim);

        if ($trim) {
            if ($trim->trashed()) {
                $trim->restore();
            }

            return $trim;
        }

        return new Trim([
            'vehicle_id' => $vehicle->id,
            'name' => $trimName,
            'name_ar' => '',
            'price_egp' => 0,
            'markup_percentage' => 0.0,
            'active' => true,
        ]);
    }

    protected function beforeSave(): void
    {
        // Always enforce zero markup and safe defaults on new records
        $this->record->markup_percentage = 0.0;

        if (! $this->record->exists) {
            $this->record->name_ar ??= '';
            $this->record->price_egp ??= 0;
        }
    }

    protected function afterSave(): void
    {
        $vehicle = $this->record->vehicle;

        if (! $vehicle) {
            return;
        }

        $vehicleUpdates = [];

        if (filled($this->data['category'] ?? null)) {
            $vehicleUpdates['category'] = (string) $this->data['category'];
        }

        $year = self::parseNullableInt($this->data['year'] ?? null);
        if ($year !== null && (int) $vehicle->year !== $year) {
            $collision = Vehicle::withTrashed()
                ->where('id', '!=', $vehicle->id)
                ->where('brand_id', $vehicle->brand_id)
                ->where('year', $year)
                ->whereRaw('LOWER(TRIM(model)) = ?', [Str::lower(Str::squish((string) $vehicle->model))])
                ->exists();

            if (! $collision) {
                $vehicleUpdates['year'] = $year;
            }
        }

        if (filled($this->data['vehicle_engine_summary'] ?? null)) {
            $vehicleUpdates['engine_summary'] = (string) $this->data['vehicle_engine_summary'];
        }

        if (! empty($vehicleUpdates)) {
            $vehicle->update($vehicleUpdates);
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

    private static function parseNullableSquishedString(mixed $state): ?string
    {
        if (blank($state)) {
            return null;
        }

        $squished = Str::squish((string) $state);

        return $squished === '' ? null : $squished;
    }

    private static function parseNullableInt(mixed $state): ?int
    {
        if (blank($state)) {
            return null;
        }

        if (is_int($state)) {
            return $state;
        }

        // Remove commas, currency labels, and spaces (e.g. "2,525,000", "2,026", "2525000.00")
        $cleaned = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', trim((string) $state)));

        if ($cleaned === null || $cleaned === '' || ! is_numeric($cleaned)) {
            return null;
        }

        return (int) round((float) $cleaned);
    }

    private static function parseNullableBool(mixed $state): ?bool
    {
        if (blank($state)) {
            return null;
        }

        if (is_bool($state)) {
            return $state;
        }

        $normalized = Str::lower(trim((string) $state));

        return match ($normalized) {
            '1', 'true', 'yes', 'y', 'on' => true,
            '0', 'false', 'no', 'n', 'off' => false,
            default => null,
        };
    }

    /**
     * @return array<mixed>|null
     */
    private static function decodeNonEmptyJsonArray(mixed $state): ?array
    {
        if (blank($state)) {
            return null;
        }

        if (is_array($state)) {
            return ! empty($state) ? $state : null;
        }

        $decoded = json_decode((string) $state, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded) || empty($decoded)) {
            return null;
        }

        return $decoded;
    }
}
