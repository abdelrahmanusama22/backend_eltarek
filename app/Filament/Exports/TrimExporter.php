<?php

namespace App\Filament\Exports;

use App\Models\Trim;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class TrimExporter extends Exporter
{
    protected static ?string $model = Trim::class;

    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with(['vehicle.brand']);
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('ID'),
            ExportColumn::make('vehicle.brand.name')->label('Brand'),
            ExportColumn::make('vehicle.model')->label('Model'),
            ExportColumn::make('vehicle.year')->label('Year'),
            ExportColumn::make('external_trim_key')->label('External Trim Key'),
            ExportColumn::make('legacy_car_id')->label('Legacy Car ID'),
            ExportColumn::make('name')->label('Trim Name'),
            ExportColumn::make('name_ar')->label('Trim Name AR'),
            ExportColumn::make('price_egp')->label('Official Price EGP'),
            ExportColumn::make('total_price')->label('Total Price EGP'),
            ExportColumn::make('booking_deposit')->label('Booking Deposit'),
            ExportColumn::make('zero_interest_price')->label('Zero Interest Price'),
            ExportColumn::make('price_9pct')->label('Install Price 9%'),
            ExportColumn::make('is_on_hold')
                ->label('Hold Status')
                ->formatStateUsing(static fn (mixed $state): string => $state ? 'Yes' : 'No'),
            ExportColumn::make('colors')->label('Colors'),
            ExportColumn::make('financing_notes')->label('Financing Notes'),
            ExportColumn::make('is_most_popular')
                ->label('Most Popular')
                ->formatStateUsing(static fn (mixed $state): string => $state ? 'Yes' : 'No'),
            ExportColumn::make('active')
                ->label('Active')
                ->formatStateUsing(static fn (mixed $state): string => $state ? 'Yes' : 'No'),
            ExportColumn::make('vehicle.category')->label('Category'),
            ExportColumn::make('vehicle.engine_summary')->label('Engine Summary'),
            ExportColumn::make('subtitle')->label('Subtitle'),
            ExportColumn::make('has_360_view')
                ->label('Has 360 View')
                ->formatStateUsing(static fn (mixed $state): string => $state ? 'Yes' : 'No'),
            ExportColumn::make('specs')
                ->label('Specifications')
                ->state(fn (Trim $record): ?string => ! empty($record->specs) ? json_encode($record->specs, JSON_UNESCAPED_UNICODE) : null),
            ExportColumn::make('highlights')
                ->label('Highlights')
                ->state(fn (Trim $record): ?string => ! empty($record->highlights) ? json_encode($record->highlights, JSON_UNESCAPED_UNICODE) : null),
            ExportColumn::make('metrics')
                ->label('Metrics')
                ->state(fn (Trim $record): ?string => ! empty($record->metrics) ? json_encode($record->metrics, JSON_UNESCAPED_UNICODE) : null),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your trim export has completed and '.Str::of('row')->counted($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Str::of('row')->counted($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
