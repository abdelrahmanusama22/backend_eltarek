<?php

use App\Services\SpecsTranslator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SECTION_CUSTOM_KEYS = [
        'tech' => 'custom_tech',
        'safety' => 'custom_safety',
        'interior' => 'custom_interior',
        'exterior' => 'custom_exterior',
    ];

    public function up(): void
    {
        $previousDriver = config('services.specs_sync.translator_driver');
        config(['services.specs_sync.translator_driver' => 'none']);

        try {
            $translator = app(SpecsTranslator::class);

            DB::table('trims')
                ->whereNotNull('specs')
                ->orderBy('id')
                ->chunkById(200, function ($trims) use ($translator): void {
                    foreach ($trims as $row) {
                        $specs = is_string($row->specs) ? json_decode($row->specs, true) : $row->specs;
                        if (! is_array($specs) || empty($specs)) {
                            continue;
                        }

                        $changed = false;

                        foreach (self::SECTION_CUSTOM_KEYS as $sectionKey => $customKey) {
                            if (! isset($specs[$sectionKey]) || ! is_array($specs[$sectionKey])) {
                                continue;
                            }

                            $section = $specs[$sectionKey];

                            // 1) Re-translate scalar English fields that still contain Arabic characters
                            foreach ($section as $fieldKey => $value) {
                                if (
                                    ! is_string($fieldKey)
                                    || $fieldKey === $customKey
                                    || str_ends_with($fieldKey, '_ar')
                                    || ! is_string($value)
                                    || preg_match('/\p{Arabic}/u', $value) !== 1
                                ) {
                                    continue;
                                }

                                $pair = $this->translateScalar($translator, $fieldKey, $value);
                                if ($pair !== null && $pair['en'] !== '' && $pair['en'] !== $value) {
                                    $arKey = $fieldKey.'_ar';
                                    if (! isset($section[$arKey]) || ! is_string($section[$arKey]) || trim($section[$arKey]) === '') {
                                        $section[$arKey] = $value;
                                    }
                                    $section[$fieldKey] = $pair['en'];
                                    $changed = true;
                                }
                            }

                            // 2) Re-translate custom_* English `value` entries that still contain Arabic characters
                            if (isset($section[$customKey]) && is_array($section[$customKey])) {
                                foreach ($section[$customKey] as $idx => $item) {
                                    if (
                                        ! is_array($item)
                                        || ! isset($item['value'])
                                        || ! is_string($item['value'])
                                        || preg_match('/\p{Arabic}/u', $item['value']) !== 1
                                    ) {
                                        continue;
                                    }

                                    $sourceKey = is_string($item['source_key'] ?? null) ? $item['source_key'] : '';
                                    $pair = $this->translateCustom($translator, $sourceKey, $item['value']);

                                    if ($pair !== null && $pair['en'] !== '' && $pair['en'] !== $item['value']) {
                                        if (! isset($item['value_ar']) || ! is_string($item['value_ar']) || trim($item['value_ar']) === '') {
                                            $item['value_ar'] = $item['value'];
                                        }
                                        $item['value'] = $pair['en'];
                                        $section[$customKey][$idx] = $item;
                                        $changed = true;
                                    }
                                }
                            }

                            $specs[$sectionKey] = $section;
                        }

                        if ($changed) {
                            // Direct DB update so model events and active_manual_override are never touched.
                            DB::table('trims')
                                ->where('id', $row->id)
                                ->update(['specs' => json_encode($specs, JSON_UNESCAPED_UNICODE)]);
                        }
                    }
                });
        } finally {
            config(['services.specs_sync.translator_driver' => $previousDriver]);
        }
    }

    public function down(): void
    {
        // Data normalization is intentionally non-reversible.
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function translateScalar(SpecsTranslator $translator, string $fieldKey, string $value): ?array
    {
        return match ($fieldKey) {
            'transmission' => $translator->translateTransmission($value),
            'screen_size' => $translator->translateScreen($value),
            'wheels_size' => $translator->translateTireType($value),
            'sunroof' => $translator->translateBoolean($value),
            default => $translator->translatePhrase($value),
        };
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function translateCustom(SpecsTranslator $translator, string $sourceKey, string $value): ?array
    {
        return match ($sourceKey) {
            'origin_country' => $translator->translateCountry($value),
            'warranty_duration' => $translator->translateWarrantyDuration($value),
            'premium_audio' => $translator->translateAudio($value),
            'ac', 'esp_system', 'traction_control', 'auto_lock', 'rear_camera', 'parking_assist', 'tinted_windows', 'power_windows' => $translator->translateBoolean($value),
            default => $translator->translatePhrase($value),
        };
    }
};
