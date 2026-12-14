<?php

namespace Tests\Feature;

use App\Events\CatalogUpdated;
use App\Models\Brand;
use App\Models\Trim;
use App\Models\Vehicle;
use App\Services\ConsumerProtectionSpecsMapper;
use App\Services\SpecsTranslator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SpecsSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_specs_translator_offline_dictionary_and_placeholders(): void
    {
        config(['services.specs_sync.translator_driver' => 'none']);
        Http::fake();

        $translator = app(SpecsTranslator::class);

        // Placeholders return null
        $this->assertNull($translator->translateWarrantyDuration('اختار مده الضمان'));
        $this->assertNull($translator->translatePhrase('-'));
        $this->assertNull($translator->translatePhrase('غير متاح'));
        $this->assertTrue($translator->isEmptyPlaceholder('0', treatZeroAsEmpty: true));

        // Booleans & CPS form codes
        $this->assertSame(['en' => 'Yes', 'ar' => 'نعم'], $translator->translateBoolean('yes'));
        $this->assertSame(['en' => 'No', 'ar' => 'لا'], $translator->translateBoolean('no'));
        $this->assertSame(['en' => 'Yes', 'ar' => 'نعم'], $translator->translateBoolean('نعم'));
        $this->assertSame(['en' => 'Dual-Zone + Rear Vents', 'ar' => 'تكييف ثنائي النطاق + مخرج خلفي'], $translator->translateBoolean('dual'));
        $this->assertSame(['en' => 'Rear Camera', 'ar' => 'كاميرا خلفية'], $translator->translateBoolean('optiona2'));
        $this->assertSame(['en' => '360° Surround Camera', 'ar' => 'كاميرا محيطية 360 درجة'], $translator->translateBoolean('optiona3'));

        // Transmissions (including CPS typo "قل حركة")
        $trans = $translator->translateTransmission('قل حركة اتوماتيك 8 سرعات');
        $this->assertSame('8-Speed Automatic', $trans['en']);
        $this->assertStringContainsString('8 سرعات', $trans['ar']);

        // Countries (including duplicated CPS values)
        $country = $translator->translateCountry('المانيا / المانيا');
        $this->assertSame(['en' => 'Germany', 'ar' => 'ألمانيا'], $country);

        // Warranties
        $warranty = $translator->translateWarrantyDuration('5 سنوات أو 150 الف كم');
        $this->assertSame('5 Years / 150,000 km', $warranty['en']);
        $this->assertSame('5 سنوات أو 150,000 كم', $warranty['ar']);

        // Tires, screens & audio
        $this->assertSame(['en' => '18" Dual-Tone Sport Wheels', 'ar' => 'جنوط رياضية 18 بوصة لونين'], $translator->translateTireType('sports_18_dual'));
        $this->assertSame(['en' => '10.1" Display', 'ar' => 'شاشة 10.1 بوصة'], $translator->translateScreen('شاشة 10.1 بوصة'));
        $this->assertSame(['en' => '8 Speakers', 'ar' => '8 سماعات'], $translator->translateAudio('8 سماعات'));

        // Zero external HTTP calls made for dictionary terms
        Http::assertNothingSent();
    }

    public function test_specs_translator_google_free_caches_and_falls_back_gracefully(): void
    {
        Cache::flush();
        config([
            'services.specs_sync.translator_driver' => 'google_free',
            'services.specs_sync.translator_timeout' => 3,
        ]);

        Http::fake([
            'translate.googleapis.com/*' => Http::sequence()
                ->push([[['Ambient Cabin Lighting', 'إضاءة داخلية محيطية', null, null, 10]]], 200)
                ->push('Too Many Requests', 429),
        ]);

        $translator = app(SpecsTranslator::class);

        // First call hits Google and caches result
        $first = $translator->translatePhrase('إضاءة داخلية محيطية');
        $this->assertSame('Ambient Cabin Lighting', $first['en']);
        $this->assertSame('إضاءة داخلية محيطية', $first['ar']);

        // Second call serves from cache without hitting HTTP again
        $second = $translator->translatePhrase('إضاءة داخلية محيطية');
        $this->assertSame($first, $second);
        Http::assertSentCount(1);

        // Third call with uncached text when Google returns 429 falls back gracefully
        $fallback = $translator->translatePhrase('ميزة خاصة جديدة');
        $this->assertSame('ميزة خاصة جديدة', $fallback['en']);
        $this->assertSame('ميزة خاصة جديدة', $fallback['ar']);
        Http::assertSentCount(2);
    }

    public function test_consumer_protection_specs_mapper_maps_all_sections_and_preserves_manual_rows(): void
    {
        config(['services.specs_sync.translator_driver' => 'none']);
        $mapper = app(ConsumerProtectionSpecsMapper::class);

        $rawSpecs = [
            'warranty_duration' => '3 سنوات أو 100 الف كم',
            'warranty_provider' => 'الوكيل',
            'origin_country' => 'المانيا',
            'importer' => 'الشركة المصرية التجارية وأوتوموتيف',
            'cylinders_count' => '4',
            'engine_capacity' => '1400',
            'power' => '150',
            'torque' => '250',
            'acceleration' => '8.4',
            'max_speed' => '224',
            'transmission_type' => 'ناقل حركة اتوماتيك 8 سرعات',
            'fuel_consumption' => '5.8',
            'fuel_tank_capacity' => '50',
            'seats_count' => '5',
            'trunk_capacity' => '425',
            'airbags_count' => '6',
            'abs_system' => 'yes',
            'esp_system' => 'yes',
            'traction_control' => 'yes',
            'brake_distribution' => 'yes',
            'ac' => 'dual',
            'tire_type' => 'alloy_18',
            'rear_camera' => 'optiona2',
            'lighting_type' => 'LED',
            'panoramic_roof' => 'yes',
            'tinted_windows' => 'yes',
            'auto_lock' => 'yes',
            'power_windows' => 'yes',
            'parking_assist' => 'yes',
            'infotainment_screen' => 'شاشة 10.1 بوصة تعمل باللمس',
            'premium_audio' => '8 سماعات',
            'accessories' => '-',
        ];

        $existingWithAdminLeather = [
            'tech' => [
                'custom_tech' => [
                    ['source_key' => 'torque', 'label' => 'Old Torque', 'label_ar' => 'عزم قديم', 'value' => '100 Nm'],
                    ['label' => 'Drive Mode', 'label_ar' => 'أنماط القيادة', 'value' => 'Sport / Eco'],
                ],
            ],
            'interior' => [
                'seats_material' => 'Nappa Leather',
                'custom_interior' => [
                    ['label' => 'Massage Seats', 'label_ar' => 'مقاعد مساج', 'value' => 'Front Only'],
                ],
            ],
        ];

        $mapped = $mapper->map($rawSpecs, $existingWithAdminLeather);

        $this->assertNotNull($mapped);

        // Tech scalars + bilingual siblings
        $this->assertSame('1400 cc (4 Cylinders)', $mapped['tech']['engine']);
        $this->assertSame('1400 سي سي (4 سلندر)', $mapped['tech']['engine_ar']);
        $this->assertSame('150 HP', $mapped['tech']['hp']);
        $this->assertSame('150 حصان', $mapped['tech']['hp_ar']);
        $this->assertSame('8-Speed Automatic', $mapped['tech']['transmission']);

        // Safety scalars
        $this->assertSame('6 Airbags', $mapped['safety']['airbags']);
        $this->assertSame('6 وسائد هوائية', $mapped['safety']['airbags_ar']);
        $this->assertSame('ABS + EBD', $mapped['safety']['abs_ebd']);

        // Interior: existing admin seats_material is NOT overwritten, while seats_count is stored in custom_interior
        $this->assertSame('Nappa Leather', $mapped['interior']['seats_material']);
        $this->assertSame('10.1" Touchscreen Display', $mapped['interior']['screen_size']);
        $seatsRow = collect($mapped['interior']['custom_interior'])->firstWhere('source_key', 'seats_count');
        $this->assertNotNull($seatsRow);
        $this->assertSame('5 Seats', $seatsRow['value']);
        $this->assertSame('5 مقاعد', $seatsRow['value_ar']);

        // Manual rows preserved; old synced `torque` row replaced cleanly (not duplicated)
        $manualTech = collect($mapped['tech']['custom_tech'])->whereNull('source_key')->values();
        $this->assertCount(1, $manualTech);
        $this->assertSame('Drive Mode', $manualTech[0]['label']);

        $torqueRows = collect($mapped['tech']['custom_tech'])->where('source_key', 'torque')->values();
        $this->assertCount(1, $torqueRows);
        $this->assertSame('250 Nm', $torqueRows[0]['value']);
        $this->assertSame('250 نيوتن.متر', $torqueRows[0]['value_ar']);

        $manualInterior = collect($mapped['interior']['custom_interior'])->whereNull('source_key')->values();
        $this->assertCount(1, $manualInterior);
        $this->assertSame('Massage Seats', $manualInterior[0]['label']);

        // Exterior
        $this->assertSame('18" Alloy Wheels', $mapped['exterior']['wheels_size']);
        $this->assertSame('Yes', $mapped['exterior']['sunroof']);

        // Blank seats_material gets backfilled
        $mappedBlank = $mapper->map($rawSpecs, []);
        $this->assertSame('5 Seats', $mappedBlank['interior']['seats_material']);
        $this->assertSame('5 مقاعد', $mappedBlank['interior']['seats_material_ar']);

        // Engine summary builder
        $this->assertSame('1.4L • 150 HP • 8-Speed Automatic', $mapper->buildEngineSummary($rawSpecs));
    }

    public function test_catalog_sync_specs_command_matches_updates_safely_and_respects_dry_run(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15));

        try {
            config([
                'services.specs_sync.url' => 'http://cps.local/api/export-specs',
                'services.specs_sync.token' => 'secret-specs-token',
                'services.specs_sync.translator_driver' => 'none',
            ]);

            $audi = Brand::create(['name' => 'Audi', 'name_ar' => 'أودي', 'active' => true]);
            $vehicleA = Vehicle::create([
                'brand_id' => $audi->id,
                'model' => 'A3',
                'model_ar' => 'A3',
                'year' => 2026,
                'category' => 'Sedan',
                'engine_summary' => '', // should be backfilled
                'starting_price_egp' => 2_500_000,
                'active' => true,
            ]);
            $vehicleB = Vehicle::create([
                'brand_id' => $audi->id,
                'model' => 'Q3',
                'model_ar' => 'Q3',
                'year' => 2026,
                'category' => 'SUV',
                'engine_summary' => 'Custom Admin Summary', // must NOT be overwritten
                'starting_price_egp' => 3_100_000,
                'active' => true,
            ]);

            $trimByCrmKey = Trim::create([
                'vehicle_id' => $vehicleA->id,
                'external_trim_key' => 'crm:3942',
                'legacy_car_id' => '3942',
                'name' => 'Audi A3 S-Line - Retail 2026',
                'name_ar' => 'أودي A3 اس لاين',
                'price_egp' => 2_500_000,
                'active' => true,
                'is_on_hold' => true,
                'gallery' => ['trims/audi-a3.jpg'],
                'specs' => [
                    'tech' => [
                        'custom_tech' => [
                            ['label' => 'Admin Note', 'label_ar' => 'ملاحظة', 'value' => 'Keep me'],
                        ],
                    ],
                ],
                'highlights' => [],
                'metrics' => [],
            ]);

            $trimByLegacyId = Trim::create([
                'vehicle_id' => $vehicleB->id,
                'external_trim_key' => null,
                'legacy_car_id' => '5001',
                'name' => 'Audi Q3 Dynamic',
                'name_ar' => 'أودي Q3 ديناميك',
                'price_egp' => 3_100_000,
                'active' => false,
                'is_on_hold' => false,
                'gallery' => [],
                'specs' => [],
                'highlights' => [],
                'metrics' => [],
            ]);

            $trimByFallback = Trim::create([
                'vehicle_id' => $vehicleA->id,
                'external_trim_key' => 'code:audi-a3-sportback',
                'legacy_car_id' => null,
                'name' => 'Audi A3 Sportback - Retail 2026',
                'name_ar' => 'أودي A3 سبورت باك',
                'price_egp' => 2_650_000,
                'active' => true,
                'is_on_hold' => false,
                'gallery' => [],
                'specs' => [],
                'highlights' => [],
                'metrics' => [],
            ]);

            $payload = [
                'success' => true,
                'data' => [
                    [
                        'id' => 1,
                        'sku' => '3942',
                        'sales_code' => null,
                        'brand_name' => 'Audi',
                        'model' => 'A3',
                        'trim' => 'Audi A3 S-Line',
                        'year' => 2026,
                        'specs' => [
                            'engine_capacity' => '1400',
                            'cylinders_count' => '4',
                            'power' => '150',
                            'transmission_type' => 'ناقل حركة اتوماتيك 8 سرعات',
                            'airbags_count' => '6',
                            'abs_system' => 'yes',
                            'brake_distribution' => 'yes',
                        ],
                    ],
                    [
                        'id' => 2,
                        'sku' => '5001',
                        'sales_code' => null,
                        'brand_name' => 'Audi',
                        'model' => 'Q3',
                        'trim' => 'Q3 Dynamic',
                        'year' => 2026,
                        'specs' => [
                            'engine_capacity' => '1500',
                            'power' => '150',
                        ],
                    ],
                    [
                        'id' => 3,
                        'sku' => '99999', // does not match by sku; should fall back to normalized name
                        'sales_code' => null,
                        'brand_name' => 'Audi',
                        'model' => 'A3',
                        'trim' => 'Audi A3 Sportback',
                        'year' => 2026,
                        'specs' => [
                            'engine_capacity' => '1400',
                            'power' => '150',
                        ],
                    ],
                    [
                        'id' => 4,
                        'sku' => '77777',
                        'sales_code' => null,
                        'brand_name' => 'UnknownBrand',
                        'model' => 'Ghost',
                        'trim' => 'Base',
                        'year' => 2026,
                        'specs' => ['power' => '100'],
                    ],
                ],
            ];

            Http::fake([
                'http://cps.local/api/export-specs*' => Http::response($payload, 200),
            ]);

            Event::fake([CatalogUpdated::class]);

            // 1) Dry-run: must make zero DB writes and zero broadcasts
            $dryExit = Artisan::call('catalog:sync-specs', ['--dry-run' => true]);
            $this->assertSame(0, $dryExit);

            Http::assertSent(function ($request): bool {
                return str_starts_with($request->url(), 'http://cps.local/api/export-specs')
                    && $request->hasHeader('Authorization', 'Bearer secret-specs-token')
                    && str_contains($request->url(), 'year_from=2025')
                    && str_contains($request->url(), 'year_to=2027');
            });

            $trimByCrmKey->refresh();
            $vehicleA->refresh();
            $this->assertArrayNotHasKey('engine', $trimByCrmKey->specs['tech'] ?? []);
            $this->assertSame('', $vehicleA->engine_summary);
            Event::assertNotDispatched(CatalogUpdated::class);

            // 2) Real run: updates specs + blank engine_summary, never touches Sales Portal fields
            $exit = Artisan::call('catalog:sync-specs');
            $this->assertSame(0, $exit);

            $trimByCrmKey->refresh();
            $trimByLegacyId->refresh();
            $trimByFallback->refresh();
            $vehicleA->refresh();
            $vehicleB->refresh();

            // Matched by crm key
            $this->assertSame('1400 cc (4 Cylinders)', $trimByCrmKey->specs['tech']['engine']);
            $this->assertSame('150 HP', $trimByCrmKey->specs['tech']['hp']);
            $this->assertSame('6 Airbags', $trimByCrmKey->specs['safety']['airbags']);
            // Preserved admin manual row & Sales Portal / curated fields
            $this->assertCount(1, collect($trimByCrmKey->specs['tech']['custom_tech'])->where('label', 'Admin Note'));
            $this->assertSame(2_500_000, $trimByCrmKey->price_egp);
            $this->assertTrue($trimByCrmKey->active);
            $this->assertTrue($trimByCrmKey->is_on_hold);
            $this->assertSame(['trims/audi-a3.jpg'], $trimByCrmKey->gallery);
            $this->assertSame('أودي A3 اس لاين', $trimByCrmKey->name_ar);

            // Matched by legacy_car_id & fallback
            $this->assertSame('150 HP', $trimByLegacyId->specs['tech']['hp']);
            $this->assertFalse($trimByLegacyId->active); // untouched
            $this->assertSame('150 HP', $trimByFallback->specs['tech']['hp']);

            // Vehicle engine_summary backfilled only when blank
            $this->assertSame('1.4L • 150 HP • 8-Speed Automatic', $vehicleA->engine_summary);
            $this->assertSame('Custom Admin Summary', $vehicleB->engine_summary);

            // Exactly 1 broadcast for the entire sync run
            Event::assertDispatchedTimes(CatalogUpdated::class, 1);

            // 3) Re-run is idempotent: 0 updates, 0 new broadcasts
            Event::fake([CatalogUpdated::class]);
            $exit2 = Artisan::call('catalog:sync-specs');
            $this->assertSame(0, $exit2);
            $this->assertStringContainsString('updated=0, unchanged=3', Artisan::output());
            Event::assertNotDispatched(CatalogUpdated::class);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_catalog_sync_specs_fails_cleanly_on_missing_url_or_http_error(): void
    {
        config(['services.specs_sync.url' => '']);
        $this->assertSame(1, Artisan::call('catalog:sync-specs'));

        config([
            'services.specs_sync.url' => 'http://cps.local/api/export-specs',
            'services.specs_sync.token' => 'wrong',
        ]);
        Http::fake([
            'http://cps.local/api/export-specs*' => Http::response(['message' => 'Unauthorized'], 401),
        ]);

        $this->assertSame(1, Artisan::call('catalog:sync-specs'));
    }
}
