<?php

namespace App\Models;

use App\Domain\Pricing\PricingService;
use App\Support\CatalogEvents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Trim extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $attributes = [
        'highlights' => '[]',
        'specs' => '[]',
        'metrics' => '[]',
        'gallery' => '[]',
        'active_manual_override' => false,
    ];

    protected $fillable = [
        'vehicle_id', 'legacy_car_id', 'external_trim_key', 'last_synced_at', 'name', 'name_ar', 'price_egp',
        'original_price_egp', 'total_price', 'booking_deposit', 'zero_interest_price',
        'price_9pct', 'markup_percentage', 'is_on_hold', 'colors', 'financing_notes',
        'is_most_popular', 'subtitle', 'has_360_view', 'view_360_url',
        'suggested_comparison_trim_id', 'highlights', 'specs', 'metrics', 'gallery',
        'in_test_drive_fleet', 'fleet_sort', 'active', 'active_manual_override',
    ];

    protected $casts = [
        'highlights' => 'array',
        'specs' => 'array',
        'metrics' => 'array',
        'gallery' => 'array',
        'is_most_popular' => 'boolean',
        'has_360_view' => 'boolean',
        'in_test_drive_fleet' => 'boolean',
        'active' => 'boolean',
        'active_manual_override' => 'boolean',
        'is_on_hold' => 'boolean',
        'markup_percentage' => 'float',
        'last_synced_at' => 'datetime',
    ];

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('active', true)
            ->where('is_on_hold', false)
            ->where('price_egp', '>', 0)
            ->whereHas('vehicle', fn (Builder $vehicle) => $vehicle->published());
    }

    protected static function booted()
    {
        static::saving(function (Trim $trim) {
            if (
                $trim->exists
                && ! CatalogEvents::isSuppressed()
                && $trim->isDirty('active')
                && ! $trim->isDirty('active_manual_override')
                && (bool) $trim->active !== (bool) $trim->getOriginal('active')
            ) {
                $trim->active_manual_override = true;
            }

            if ($trim->price_egp <= 0) {
                $trim->active = false;
            }
        });

        $updateVehiclePrice = function (Trim $trim) {
            if ($trim->vehicle_id) {
                $vehicle = Vehicle::find($trim->vehicle_id);
                if ($vehicle) {
                    $min = Trim::where('vehicle_id', $vehicle->id)
                        ->where('active', true)
                        ->where('is_on_hold', false)
                        ->where('price_egp', '>', 0)
                        ->min('price_egp');
                    $vehicle->updateQuietly(['starting_price_egp' => (int) ($min ?? 0)]);
                }
            }
        };

        static::saved(function (Trim $trim) use ($updateVehiclePrice) {
            $updateVehiclePrice($trim);
            CatalogEvents::broadcast();
        });
        static::deleted(function (Trim $trim) use ($updateVehiclePrice) {
            $updateVehiclePrice($trim);
            CatalogEvents::broadcast();
        });
        static::restored(function (Trim $trim) use ($updateVehiclePrice) {
            $updateVehiclePrice($trim);
            CatalogEvents::broadcast();
        });
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /**
     * Check whether this trim (or a provided specs array) contains any non-empty spec values
     * in `tech`, `safety`, `interior`, or `exterior`.
     */
    public function hasSpecs(?array $specs = null): bool
    {
        return self::specsNotEmpty($specs ?? $this->specs);
    }

    /**
     * Determine whether a specs payload has any non-empty value across the 4 standard sections.
     */
    public static function specsNotEmpty(mixed $specs): bool
    {
        if (! is_array($specs) || empty($specs)) {
            return false;
        }

        foreach (['tech', 'safety', 'interior', 'exterior'] as $sectionKey) {
            $section = $specs[$sectionKey] ?? null;
            if (! is_array($section) || empty($section)) {
                continue;
            }

            foreach ($section as $value) {
                if (is_array($value)) {
                    foreach ($value as $item) {
                        if (is_array($item)) {
                            $itemVal = $item['value'] ?? $item['value_ar'] ?? null;
                            if ((is_string($itemVal) && trim($itemVal) !== '') || is_numeric($itemVal)) {
                                return true;
                            }
                        } elseif ((is_string($item) && trim($item) !== '') || is_numeric($item)) {
                            return true;
                        }
                    }
                } elseif ((is_string($value) && trim($value) !== '') || is_numeric($value)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function getResolvedGalleryAttribute(): array
    {
        $gallery = $this->gallery ?? [];

        return array_values(array_map(function ($path) {
            if (empty($path)) {
                return '';
            }
            if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                return $path;
            }
            $clean = ltrim((string) $path, '/');
            if (str_starts_with($clean, 'storage/')) {
                $clean = substr($clean, 8);
            }
            if (str_starts_with($clean, 'media/')) {
                $clean = substr($clean, 6);
            }
            if (str_starts_with($clean, 'assets/')) {
                return '/'.$clean;
            }

            return '/media/'.$clean;
        }, array_filter((array) $gallery)));
    }

    /**
     * Official price only (markup disabled).
     */
    public function getExecutivePriceAttribute(): int
    {
        return PricingService::executivePrice($this)->egp;
    }

    public function toApi(): array
    {
        $officialPrice = PricingService::executivePrice($this)->egp;

        return [
            'id' => $this->id,
            'vehicle_id' => $this->vehicle_id,
            'name' => $this->name,
            'name_ar' => $this->name_ar,
            'price_egp' => $officialPrice,
            'official_price_egp' => $officialPrice,
            'original_price_egp' => $this->original_price_egp,
            'is_most_popular' => $this->is_most_popular,
            'subtitle' => $this->subtitle,
            'has_360_view' => $this->has_360_view,
            'view_360_url' => $this->view_360_url,
            'suggested_comparison_trim_id' => $this->suggested_comparison_trim_id,
            'highlights' => $this->highlights ?? [],
            'specs' => $this->specs ?? [],
            'metrics' => $this->metrics ?? [],
            'gallery' => $this->resolved_gallery,
            // Pricing details (markup disabled — official price only)
            'markup_percentage' => 0.0,
            'executive_price' => $officialPrice,
            'total_price' => $this->total_price,
            'booking_deposit' => $this->booking_deposit,
            'zero_interest_price' => $this->zero_interest_price,
            'price_9pct' => $this->price_9pct,
            // Availability
            'is_on_hold' => $this->is_on_hold,
            'colors' => $this->colors,
            'financing_notes' => $this->financing_notes,
        ];
    }
}
