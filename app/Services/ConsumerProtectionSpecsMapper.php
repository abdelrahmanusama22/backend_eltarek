<?php

namespace App\Services;

use Illuminate\Support\Str;

class ConsumerProtectionSpecsMapper
{
    public function __construct(
        private readonly SpecsTranslator $translator,
    ) {}

    /**
     * Map raw Consumer_Protection_System `specs` into backend_eltarek's 4-section bilingual structure,
     * preserving any manually added admin `custom_*` rows (rows without `source_key`) and existing
     * non-empty scalar fields when the source value is absent.
     *
     * @param  array<string, mixed>  $rawSpecs
     * @param  array<string, mixed>  $existingSpecs
     * @return array<string, mixed>|null Returns null if rawSpecs contains zero mappable values.
     */
    public function map(array $rawSpecs, array $existingSpecs = []): ?array
    {
        $mappedAny = false;

        $tech = $this->normalizeSection($existingSpecs['tech'] ?? [], 'custom_tech');
        $safety = $this->normalizeSection($existingSpecs['safety'] ?? [], 'custom_safety');
        $interior = $this->normalizeSection($existingSpecs['interior'] ?? [], 'custom_interior');
        $exterior = $this->normalizeSection($existingSpecs['exterior'] ?? [], 'custom_exterior');

        // ------------------------------------------------------------------ TECH
        $enginePair = $this->formatEngine($rawSpecs['engine_capacity'] ?? null, $rawSpecs['cylinders_count'] ?? null);
        if ($enginePair !== null) {
            $tech['engine'] = $enginePair['en'];
            $tech['engine_ar'] = $enginePair['ar'];
            $mappedAny = true;
        }

        $hpPair = $this->formatPower($rawSpecs['power'] ?? null);
        if ($hpPair !== null) {
            $tech['hp'] = $hpPair['en'];
            $tech['hp_ar'] = $hpPair['ar'];
            $mappedAny = true;
        }

        $transmissionPair = $this->translator->translateTransmission($rawSpecs['transmission_type'] ?? null);
        if ($transmissionPair !== null) {
            $tech['transmission'] = $transmissionPair['en'];
            $tech['transmission_ar'] = $transmissionPair['ar'];
            $mappedAny = true;
        }

        $syncedTechCustom = [];
        $this->pushIfPresent($syncedTechCustom, 'cylinders_count', 'Cylinders', 'عدد السلندرات', $this->formatCylinders($rawSpecs['cylinders_count'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedTechCustom, 'torque', 'Torque', 'عزم الدوران', $this->formatTorque($rawSpecs['torque'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedTechCustom, 'acceleration', 'Acceleration (0-100 km/h)', 'التسارع (0-100 كم/س)', $this->formatAcceleration($rawSpecs['acceleration'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedTechCustom, 'max_speed', 'Top Speed', 'السرعة القصوى', $this->formatMaxSpeed($rawSpecs['max_speed'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedTechCustom, 'fuel_consumption', 'Fuel Consumption', 'استهلاك الوقود', $this->formatFuelConsumption($rawSpecs['fuel_consumption'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedTechCustom, 'fuel_tank_capacity', 'Fuel Tank Capacity', 'سعة خزان الوقود', $this->formatLiters($rawSpecs['fuel_tank_capacity'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedTechCustom, 'warranty_duration', 'Warranty', 'مدة الضمان', $this->translator->translateWarrantyDuration($rawSpecs['warranty_duration'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedTechCustom, 'warranty_provider', 'Warranty Provider', 'منفذ الضمان', $this->translator->translatePhrase($rawSpecs['warranty_provider'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedTechCustom, 'origin_country', 'Country of Origin', 'بلد المنشأ', $this->translator->translateCountry($rawSpecs['origin_country'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedTechCustom, 'importer', 'Authorized Importer', 'الوكيل المستورد', $this->translator->translatePhrase($rawSpecs['importer'] ?? null), $mappedAny);

        $tech['custom_tech'] = $this->mergeCustomItems($tech['custom_tech'], $syncedTechCustom);

        // ------------------------------------------------------------------ SAFETY
        $airbagsPair = $this->formatAirbags($rawSpecs['airbags_count'] ?? null);
        if ($airbagsPair !== null) {
            $safety['airbags'] = $airbagsPair['en'];
            $safety['airbags_ar'] = $airbagsPair['ar'];
            $mappedAny = true;
        }

        $absEbdPair = $this->formatAbsEbd($rawSpecs['abs_system'] ?? null, $rawSpecs['brake_distribution'] ?? null);
        if ($absEbdPair !== null) {
            $safety['abs_ebd'] = $absEbdPair['en'];
            $safety['abs_ebd_ar'] = $absEbdPair['ar'];
            $mappedAny = true;
        }

        $syncedSafetyCustom = [];
        $this->pushIfPresent($syncedSafetyCustom, 'esp_system', 'Electronic Stability Program (ESP)', 'نظام الثبات الإلكتروني (ESP)', $this->translator->translateBoolean($rawSpecs['esp_system'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedSafetyCustom, 'traction_control', 'Traction Control', 'نظام منع الانزلاق', $this->translator->translateBoolean($rawSpecs['traction_control'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedSafetyCustom, 'auto_lock', 'Automatic Door Lock', 'غلق أوتوماتيك للأبواب', $this->translator->translateBoolean($rawSpecs['auto_lock'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedSafetyCustom, 'rear_camera', 'Camera', 'الكاميرا', $this->translator->translateBoolean($rawSpecs['rear_camera'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedSafetyCustom, 'parking_assist', 'Parking Assist', 'مساعد صف السيارة', $this->translator->translateBoolean($rawSpecs['parking_assist'] ?? null), $mappedAny);

        $safety['custom_safety'] = $this->mergeCustomItems($safety['custom_safety'], $syncedSafetyCustom);

        // ------------------------------------------------------------------ INTERIOR
        $seatsPair = $this->formatSeatsCount($rawSpecs['seats_count'] ?? null);
        if ($seatsPair !== null) {
            // Only backfill seats_material if currently blank so admin leather/fabric values are never overwritten
            if (blank($interior['seats_material'] ?? null)) {
                $interior['seats_material'] = $seatsPair['en'];
                $interior['seats_material_ar'] = $seatsPair['ar'];
            }
            $mappedAny = true;
        }

        $screenPair = $this->translator->translateScreen($rawSpecs['infotainment_screen'] ?? null);
        if ($screenPair !== null) {
            $interior['screen_size'] = $screenPair['en'];
            $interior['screen_size_ar'] = $screenPair['ar'];
            $mappedAny = true;
        }

        $syncedInteriorCustom = [];
        $this->pushIfPresent($syncedInteriorCustom, 'seats_count', 'Number of Seats', 'عدد المقاعد', $seatsPair, $mappedAny);
        $this->pushIfPresent($syncedInteriorCustom, 'trunk_capacity', 'Trunk Capacity', 'سعة صندوق الأمتعة', $this->formatLiters($rawSpecs['trunk_capacity'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedInteriorCustom, 'ac', 'Air Conditioning', 'التكييف', $this->translator->translateBoolean($rawSpecs['ac'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedInteriorCustom, 'power_windows', 'Power Windows', 'زجاج كهربائي', $this->translator->translateBoolean($rawSpecs['power_windows'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedInteriorCustom, 'premium_audio', 'Audio System', 'النظام الصوتي', $this->translator->translateAudio($rawSpecs['premium_audio'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedInteriorCustom, 'accessories', 'Accessories', 'الإكسسوارات', $this->translator->translatePhrase($rawSpecs['accessories'] ?? null), $mappedAny);

        $interior['custom_interior'] = $this->mergeCustomItems($interior['custom_interior'], $syncedInteriorCustom);

        // ------------------------------------------------------------------ EXTERIOR
        $wheelsPair = $this->translator->translateTireType($rawSpecs['tire_type'] ?? null);
        if ($wheelsPair !== null) {
            $exterior['wheels_size'] = $wheelsPair['en'];
            $exterior['wheels_size_ar'] = $wheelsPair['ar'];
            $mappedAny = true;
        }

        $sunroofPair = $this->translator->translateBoolean($rawSpecs['panoramic_roof'] ?? null);
        if ($sunroofPair !== null) {
            $exterior['sunroof'] = $sunroofPair['en'];
            $exterior['sunroof_ar'] = $sunroofPair['ar'];
            $mappedAny = true;
        }

        $syncedExteriorCustom = [];
        $this->pushIfPresent($syncedExteriorCustom, 'lighting_type', 'Lighting', 'نوع الإضاءة', $this->translator->translatePhrase($rawSpecs['lighting_type'] ?? null), $mappedAny);
        $this->pushIfPresent($syncedExteriorCustom, 'tinted_windows', 'Tinted Windows', 'زجاج معتم', $this->translator->translateBoolean($rawSpecs['tinted_windows'] ?? null), $mappedAny);

        $exterior['custom_exterior'] = $this->mergeCustomItems($exterior['custom_exterior'], $syncedExteriorCustom);

        if (! $mappedAny) {
            return null;
        }

        return [
            'tech' => $tech,
            'safety' => $safety,
            'interior' => $interior,
            'exterior' => $exterior,
        ];
    }

    /**
     * Build a concise English engine summary for backfilling empty `vehicles.engine_summary`.
     *
     * @param  array<string, mixed>  $rawSpecs
     */
    public function buildEngineSummary(array $rawSpecs): ?string
    {
        $parts = [];

        $engineCap = $rawSpecs['engine_capacity'] ?? null;
        if (! $this->translator->isEmptyPlaceholder($engineCap, treatZeroAsEmpty: true)) {
            $num = $this->extractNumber($engineCap);
            if ($num !== null && $num > 0) {
                $parts[] = $num >= 100
                    ? number_format($num / 1000, 1).'L'
                    : $num.'L';
            }
        }

        $hp = $this->formatPower($rawSpecs['power'] ?? null);
        if ($hp !== null) {
            $parts[] = $hp['en'];
        }

        $trans = $this->translator->translateTransmission($rawSpecs['transmission_type'] ?? null);
        if ($trans !== null) {
            $parts[] = $trans['en'];
        }

        return ! empty($parts) ? implode(' • ', $parts) : null;
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>
     */
    private function normalizeSection(mixed $section, string $customKey): array
    {
        if (! is_array($section)) {
            return [$customKey => []];
        }

        if (! isset($section[$customKey]) || ! is_array($section[$customKey])) {
            $section[$customKey] = [];
        }

        return $section;
    }

    /**
     * Preserve admin-added rows (rows without `source_key`) and replace synced rows cleanly.
     *
     * @param  array<int, mixed>  $existing
     * @param  array<int, array<string, string>>  $synced
     * @return array<int, array<string, mixed>>
     */
    private function mergeCustomItems(array $existing, array $synced): array
    {
        $manualItems = [];
        foreach ($existing as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (empty($item['source_key'])) {
                $manualItems[] = $item;
            }
        }

        return array_values(array_merge($synced, $manualItems));
    }

    /**
     * @param  array<int, array<string, string>>  $list
     * @param  array{en: string, ar: string}|null  $pair
     */
    private function pushIfPresent(
        array &$list,
        string $sourceKey,
        string $labelEn,
        string $labelAr,
        ?array $pair,
        bool &$mappedAny,
    ): void {
        if ($pair === null || trim($pair['en']) === '') {
            return;
        }

        $list[] = [
            'source_key' => $sourceKey,
            'label' => $labelEn,
            'label_ar' => $labelAr,
            'value' => $pair['en'],
            'value_ar' => $pair['ar'],
        ];
        $mappedAny = true;
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatEngine(mixed $capacity, mixed $cylinders): ?array
    {
        $capEmpty = $this->translator->isEmptyPlaceholder($capacity, treatZeroAsEmpty: true, treatNoAsEmpty: true);
        $cylEmpty = $this->translator->isEmptyPlaceholder($cylinders, treatZeroAsEmpty: true, treatNoAsEmpty: true);

        if ($capEmpty && $cylEmpty) {
            return null;
        }

        $capStrEn = '';
        $capStrAr = '';
        if (! $capEmpty) {
            $cleanCap = Str::squish((string) $capacity);
            $turbo = str_contains(Str::lower($cleanCap), 'turbo') || preg_match('/\d-?t\b/i', $cleanCap) === 1;
            $num = $this->extractNumber($cleanCap);

            if (str_contains(Str::lower($cleanCap), 'kwh') && $num !== null) {
                $capStrEn = "{$num} kWh Electric";
                $capStrAr = "{$num} كيلووات/ساعة كهربائي";
            } elseif ($num !== null && $num >= 100) {
                $capInt = (int) round($num);
                $capStrEn = "{$capInt} cc".($turbo ? ' Turbo' : '');
                $capStrAr = "{$capInt} سي سي".($turbo ? ' تيربو' : '');
            } elseif ($num !== null && $num > 0) {
                $capStrEn = "{$num}L".($turbo ? ' Turbo' : '');
                $capStrAr = "{$num} لتر".($turbo ? ' تيربو' : '');
            } else {
                $capStrEn = $cleanCap;
                $capStrAr = $cleanCap;
            }
        }

        $cylInt = ! $cylEmpty ? (int) round((float) ($this->extractNumber($cylinders) ?? 0)) : 0;

        if ($capStrEn !== '' && $cylInt > 0) {
            return [
                'en' => "{$capStrEn} ({$cylInt} Cylinders)",
                'ar' => "{$capStrAr} ({$cylInt} سلندر)",
            ];
        }

        if ($capStrEn !== '') {
            return ['en' => $capStrEn, 'ar' => $capStrAr];
        }

        return $cylInt > 0
            ? ['en' => "{$cylInt} Cylinders", 'ar' => "{$cylInt} سلندر"]
            : null;
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatCylinders(mixed $cylinders): ?array
    {
        if ($this->translator->isEmptyPlaceholder($cylinders, treatZeroAsEmpty: true, treatNoAsEmpty: true)) {
            return null;
        }

        $num = $this->extractNumber($cylinders);
        if ($num === null || $num <= 0) {
            return null;
        }
        $int = (int) round($num);

        return ['en' => "{$int} Cylinders", 'ar' => "{$int} سلندر"];
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatPower(mixed $power): ?array
    {
        if ($this->translator->isEmptyPlaceholder($power, treatZeroAsEmpty: true, treatNoAsEmpty: true)) {
            return null;
        }

        $num = $this->extractNumber($power);
        if ($num === null || $num <= 0) {
            return null;
        }
        $int = (int) round($num);

        return ['en' => "{$int} HP", 'ar' => "{$int} حصان"];
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatTorque(mixed $torque): ?array
    {
        if ($this->translator->isEmptyPlaceholder($torque, treatZeroAsEmpty: true, treatNoAsEmpty: true)) {
            return null;
        }

        $clean = Str::squish((string) $torque);
        // Ignore obviously invalid "0 @ 4500"
        if (preg_match('/^0\s*[@\/]/', $clean)) {
            return null;
        }

        if (is_numeric($clean)) {
            return ['en' => "{$clean} Nm", 'ar' => "{$clean} نيوتن.متر"];
        }

        // Standardize "250 @ 1500 - 3500" or "340 NM @ 2000 - 4000"
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(?:nm)?\s*@\s*([\d,\s\-]+)(?:rpm)?$/i', $clean, $m)) {
            $val = $m[1];
            $rpm = Str::squish($m[2]);

            return [
                'en' => "{$val} Nm @ {$rpm} rpm",
                'ar' => "{$val} نيوتن.متر @ {$rpm} لفة/د",
            ];
        }

        return [
            'en' => str_ireplace('nm', 'Nm', $clean),
            'ar' => str_ireplace('nm', 'نيوتن.متر', $clean),
        ];
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatAcceleration(mixed $accel): ?array
    {
        if ($this->translator->isEmptyPlaceholder($accel, treatZeroAsEmpty: true, treatNoAsEmpty: true)) {
            return null;
        }

        $num = $this->extractNumber($accel);
        if ($num === null || $num <= 0) {
            return null;
        }

        $formatted = rtrim(rtrim(number_format($num, 1, '.', ''), '0'), '.');

        return ['en' => "{$formatted} s", 'ar' => "{$formatted} ثانية"];
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatMaxSpeed(mixed $speed): ?array
    {
        if ($this->translator->isEmptyPlaceholder($speed, treatZeroAsEmpty: true, treatNoAsEmpty: true)) {
            return null;
        }

        $num = $this->extractNumber($speed);
        if ($num === null || $num <= 0) {
            return null;
        }
        $int = (int) round($num);

        return ['en' => "{$int} km/h", 'ar' => "{$int} كم/س"];
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatFuelConsumption(mixed $fuel): ?array
    {
        if ($this->translator->isEmptyPlaceholder($fuel, treatZeroAsEmpty: true, treatNoAsEmpty: true)) {
            return null;
        }

        $clean = Str::squish((string) $fuel);
        // Strip existing unit if already present
        $clean = trim(preg_replace('/(l\s*\/\s*100\s*km|لتر\s*\/\s*100\s*كم)/iu', '', $clean) ?? $clean);

        if ($clean === '' || (is_numeric($clean) && (float) $clean <= 0)) {
            return null;
        }

        return ['en' => "{$clean} L/100km", 'ar' => "{$clean} لتر/100 كم"];
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatLiters(mixed $value): ?array
    {
        if ($this->translator->isEmptyPlaceholder($value, treatZeroAsEmpty: true, treatNoAsEmpty: true)) {
            return null;
        }

        $num = $this->extractNumber($value);
        if ($num === null || $num <= 0) {
            return null;
        }

        $formatted = rtrim(rtrim(number_format($num, 1, '.', ''), '0'), '.');

        return ['en' => "{$formatted} L", 'ar' => "{$formatted} لتر"];
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatSeatsCount(mixed $value): ?array
    {
        if ($this->translator->isEmptyPlaceholder($value, treatZeroAsEmpty: true, treatNoAsEmpty: true)) {
            return null;
        }

        $num = $this->extractNumber($value);
        if ($num === null || $num <= 0) {
            return null;
        }
        $int = (int) round($num);

        return ['en' => "{$int} Seats", 'ar' => "{$int} مقاعد"];
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatAirbags(mixed $value): ?array
    {
        if ($this->translator->isEmptyPlaceholder($value, treatZeroAsEmpty: true)) {
            return null;
        }

        $clean = Str::squish((string) $value);
        if (in_array(Str::lower($clean), ['no', 'لا يوجد', 'لا'], true)) {
            return ['en' => 'None', 'ar' => 'لا يوجد'];
        }

        $num = $this->extractNumber($clean);
        if ($num !== null && $num > 0) {
            $int = (int) round($num);

            return [
                'en' => $int === 1 ? '1 Airbag' : "{$int} Airbags",
                'ar' => $int === 1 ? 'وسادة هوائية واحدة' : ($int === 2 ? 'وسادتان هوائيتان' : "{$int} وسائد هوائية"),
            ];
        }

        return $this->translator->translatePhrase($clean);
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function formatAbsEbd(mixed $abs, mixed $ebd): ?array
    {
        $absPair = $this->translator->translateBoolean($abs);
        $ebdPair = $this->translator->translateBoolean($ebd);

        if ($absPair === null && $ebdPair === null) {
            return null;
        }

        $hasAbs = $absPair !== null && $absPair['en'] === 'Yes';
        $hasEbd = $ebdPair !== null && $ebdPair['en'] === 'Yes';

        if ($hasAbs && $hasEbd) {
            return ['en' => 'ABS + EBD', 'ar' => 'ABS + توزيع إلكتروني للفرامل EBD'];
        }
        if ($hasAbs) {
            return ['en' => 'ABS', 'ar' => 'نظام منع انغلاق المكابح ABS'];
        }
        if ($hasEbd) {
            return ['en' => 'EBD', 'ar' => 'توزيع إلكتروني للفرامل EBD'];
        }

        return ['en' => 'No', 'ar' => 'لا يوجد'];
    }

    private function extractNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $str = str_replace(',', '', trim((string) $value));
        if (preg_match('/(\d+(?:\.\d+)?)/', $str, $m)) {
            return (float) $m[1];
        }

        return null;
    }
}
