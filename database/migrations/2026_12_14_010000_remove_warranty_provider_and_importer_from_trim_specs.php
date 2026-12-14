<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const EXCLUDED_SOURCE_KEYS = [
        'warranty_provider',
        'importer',
    ];

    private const EXCLUDED_LABELS_EN = [
        'warranty provider',
        'authorized importer',
    ];

    private const EXCLUDED_LABELS_AR = [
        'منفذ الضمان',
        'الوكيل المستورد',
    ];

    private const SECTION_CUSTOM_KEYS = [
        'tech' => 'custom_tech',
        'safety' => 'custom_safety',
        'interior' => 'custom_interior',
        'exterior' => 'custom_exterior',
    ];

    public function up(): void
    {
        DB::table('trims')
            ->whereNotNull('specs')
            ->orderBy('id')
            ->chunkById(200, function ($trims): void {
                foreach ($trims as $row) {
                    $specs = is_string($row->specs) ? json_decode($row->specs, true) : $row->specs;
                    if (! is_array($specs) || empty($specs)) {
                        continue;
                    }

                    $changed = false;

                    foreach (self::SECTION_CUSTOM_KEYS as $sectionKey => $customKey) {
                        if (! isset($specs[$sectionKey][$customKey]) || ! is_array($specs[$sectionKey][$customKey])) {
                            continue;
                        }

                        $original = $specs[$sectionKey][$customKey];
                        $filtered = array_values(array_filter(
                            $original,
                            fn (mixed $item): bool => ! $this->shouldRemoveItem($item),
                        ));

                        if (count($filtered) !== count($original)) {
                            $specs[$sectionKey][$customKey] = $filtered;
                            $changed = true;
                        }
                    }

                    if ($changed) {
                        // Direct query update so model events and active_manual_override are never touched.
                        DB::table('trims')
                            ->where('id', $row->id)
                            ->update(['specs' => json_encode($specs, JSON_UNESCAPED_UNICODE)]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Data cleanup is intentionally non-reversible.
    }

    private function shouldRemoveItem(mixed $item): bool
    {
        if (! is_array($item)) {
            return false;
        }

        $sourceKey = strtolower(trim((string) ($item['source_key'] ?? '')));
        if ($sourceKey !== '' && in_array($sourceKey, self::EXCLUDED_SOURCE_KEYS, true)) {
            return true;
        }

        $labelEn = strtolower(trim((string) ($item['label'] ?? '')));
        if ($labelEn !== '' && in_array($labelEn, self::EXCLUDED_LABELS_EN, true)) {
            return true;
        }

        $labelAr = trim((string) ($item['label_ar'] ?? ''));
        if ($labelAr !== '' && in_array($labelAr, self::EXCLUDED_LABELS_AR, true)) {
            return true;
        }

        return false;
    }
};
