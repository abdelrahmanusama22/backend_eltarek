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

        // warranty_duration and origin_country remain synced; warranty_provider and importer are excluded
        $this->assertNotNull(collect($mapped['tech']['custom_tech'])->firstWhere('source_key', 'warranty_duration'));
        $originRow = collect($mapped['tech']['custom_tech'])->firstWhere('source_key', 'origin_country');
        $this->assertNotNull($originRow);
        $this->assertSame('Germany', $originRow['value']);
        $this->assertSame('ألمانيا', $originRow['value_ar']);

        $this->assertNull(collect($mapped['tech']['custom_tech'])->firstWhere('source_key', 'warranty_provider'));
        $this->assertNull(collect($mapped['tech']['custom_tech'])->firstWhere('source_key', 'importer'));
        $this->assertNull(collect($mapped['tech']['custom_tech'])->firstWhere('label', 'Warranty Provider'));
        $this->assertNull(collect($mapped['tech']['custom_tech'])->firstWhere('label', 'Authorized Importer'));

        // Payload containing ONLY warranty_provider and importer produces null (nothing mappable)
        $this->assertNull($mapper->map([
            'warranty_provider' => 'الوكيل',
            'importer' => 'غبور مصر',
        ]));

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

            // Matched by legacy_car_id & fallback (auto-activated because specs are now present & not manually overridden)
            $this->assertSame('150 HP', $trimByLegacyId->specs['tech']['hp']);
            $this->assertTrue($trimByLegacyId->active);
            $this->assertFalse($trimByLegacyId->active_manual_override);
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

    public function test_push_specs_endpoint_enforces_token_authentication(): void
    {
        // Fail-closed 403 when token is not configured on backend
        config(['services.specs_sync.token' => '']);
        $this->postJson('/api/sync/specs', ['cars' => []])
            ->assertStatus(403);

        // Configure token
        config(['services.specs_sync.token' => 'super-secret-push-token']);

        // Missing token -> 401
        $this->postJson('/api/sync/specs', ['cars' => []])
            ->assertStatus(401);

        // Invalid Bearer token -> 403
        $this->withToken('wrong-token')
            ->postJson('/api/sync/specs', ['cars' => []])
            ->assertStatus(403);

        // Invalid X-Specs-Export-Token -> 403
        $this->withHeader('X-Specs-Export-Token', 'wrong-token')
            ->postJson('/api/sync/specs', ['cars' => []])
            ->assertStatus(403);

        // Missing `cars` payload -> 422 when authenticated
        $this->withToken('super-secret-push-token')
            ->postJson('/api/sync/specs', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cars']);

        // Valid Authorization: Bearer token -> 200
        $this->withToken('super-secret-push-token')
            ->postJson('/api/sync/specs', ['cars' => []])
            ->assertOk()
            ->assertJsonPath('received', 0);

        // Valid X-Specs-Export-Token header -> 200
        $this->withHeader('X-Specs-Export-Token', 'super-secret-push-token')
            ->postJson('/api/sync/specs', ['cars' => []])
            ->assertOk()
            ->assertJsonPath('received', 0);
    }

    public function test_push_specs_endpoint_updates_trims_supports_dry_run_preserves_custom_and_sales_fields(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15));

        try {
            config([
                'services.specs_sync.token' => 'super-secret-push-token',
                'services.specs_sync.translator_driver' => 'none',
            ]);

            $audi = Brand::create(['name' => 'Audi', 'name_ar' => 'أودي', 'active' => true]);

            $vehicle2026 = Vehicle::create([
                'brand_id' => $audi->id,
                'model' => 'Q2',
                'model_ar' => 'Q2',
                'year' => 2026,
                'category' => 'SUV',
                'engine_summary' => '',
                'starting_price_egp' => 2_400_000,
                'active' => true,
            ]);

            $vehicle2024OutOfWindow = Vehicle::create([
                'brand_id' => $audi->id,
                'model' => 'Q2',
                'model_ar' => 'Q2',
                'year' => 2024,
                'category' => 'SUV',
                'engine_summary' => '',
                'starting_price_egp' => 1_900_000,
                'active' => true,
            ]);

            $trimCrm = Trim::create([
                'vehicle_id' => $vehicle2026->id,
                'external_trim_key' => 'crm:4072',
                'legacy_car_id' => '4072',
                'name' => 'Audi Q2 Sline - Retail 2026',
                'name_ar' => 'أودي Q2 اس لاين',
                'price_egp' => 2_400_000,
                'active' => true,
                'is_on_hold' => true,
                'gallery' => ['trims/q2.jpg'],
                'specs' => [
                    'tech' => [
                        'custom_tech' => [
                            ['label' => 'VIP Package', 'label_ar' => 'باقة VIP', 'value' => 'Included'],
                        ],
                    ],
                ],
                'highlights' => [],
                'metrics' => [],
            ]);

            $trimFlatFallback = Trim::create([
                'vehicle_id' => $vehicle2026->id,
                'external_trim_key' => null,
                'legacy_car_id' => null,
                'name' => 'Audi Q2 Advanced - Retail 2026',
                'name_ar' => 'أودي Q2 ادفانسد',
                'price_egp' => 2_250_000,
                'active' => false,
                'is_on_hold' => false,
                'gallery' => [],
                'specs' => [],
                'highlights' => [],
                'metrics' => [],
            ]);

            $trimOutOfWindow = Trim::create([
                'vehicle_id' => $vehicle2024OutOfWindow->id,
                'external_trim_key' => 'crm:1001',
                'legacy_car_id' => '1001',
                'name' => 'Audi Q2 Old 2024',
                'name_ar' => 'أودي Q2 2024',
                'price_egp' => 1_900_000,
                'active' => true,
                'is_on_hold' => false,
                'gallery' => [],
                'specs' => [],
                'highlights' => [],
                'metrics' => [],
            ]);

            $cars = [
                // 1) Nested `/api/export-specs` shape matched by crm:{sku}
                [
                    'id' => 119,
                    'sku' => '4072',
                    'sales_code' => null,
                    'brand_name' => 'Audi',
                    'model' => 'Q2',
                    'trim' => 'Audi Q2 Sline',
                    'year' => 2026,
                    'specs' => [
                        'engine_capacity' => '1395',
                        'cylinders_count' => '4',
                        'power' => '150',
                        'transmission_type' => 'ناقل حركة اتوماتيك 8 سرعات',
                        'airbags_count' => '6',
                        'abs_system' => 'yes',
                        'brake_distribution' => 'yes',
                    ],
                ],
                // 2) Flat raw CPS `Car` shape (`trims` + top-level spec columns) matched by fallback name
                [
                    'id' => 120,
                    'sku' => '99999',
                    'brand_name' => 'Audi',
                    'model' => 'Q2',
                    'trims' => 'Audi Q2 Advanced',
                    'year' => 2026,
                    'engine_capacity' => '1395',
                    'power' => '150',
                ],
                // 3) Out-of-window year (2024 outside 2025-2027) -> must be skipped
                [
                    'id' => 121,
                    'sku' => '1001',
                    'brand_name' => 'Audi',
                    'model' => 'Q2',
                    'trim' => 'Audi Q2 Old 2024',
                    'year' => 2024,
                    'specs' => ['power' => '150'],
                ],
                // 4) Unmatched in-window car
                [
                    'id' => 122,
                    'sku' => '88888',
                    'brand_name' => 'GhostBrand',
                    'model' => 'Unknown',
                    'trim' => 'Base',
                    'year' => 2026,
                    'specs' => ['power' => '100'],
                ],
            ];

            Event::fake([CatalogUpdated::class]);

            // A) dry_run: true -> zero DB writes, zero broadcasts
            $this->withToken('super-secret-push-token')
                ->postJson('/api/sync/specs', [
                    'cars' => $cars,
                    'dry_run' => true,
                ])
                ->assertOk()
                ->assertJson([
                    'dry_run' => true,
                    'window' => ['min' => 2025, 'max' => 2027],
                    'received' => 4,
                    'matched' => 2,
                    'updated' => 2,
                    'unchanged' => 0,
                    'unmatched' => 1,
                    'skipped_empty_specs' => 0,
                    'skipped_out_of_window' => 1,
                    'engine_summaries_backfilled' => 1,
                ]);

            $trimCrm->refresh();
            $vehicle2026->refresh();
            $this->assertArrayNotHasKey('engine', $trimCrm->specs['tech'] ?? []);
            $this->assertSame('', $vehicle2026->engine_summary);
            Event::assertNotDispatched(CatalogUpdated::class);

            // B) Live push -> persists specs, preserves manual rows & Sales Portal fields, 1 broadcast
            $this->withToken('super-secret-push-token')
                ->postJson('/api/sync/specs', [
                    'cars' => $cars,
                    'dry_run' => false,
                ])
                ->assertOk()
                ->assertJson([
                    'dry_run' => false,
                    'window' => ['min' => 2025, 'max' => 2027],
                    'received' => 4,
                    'matched' => 2,
                    'updated' => 2,
                    'unchanged' => 0,
                    'unmatched' => 1,
                    'skipped_empty_specs' => 0,
                    'skipped_out_of_window' => 1,
                    'engine_summaries_backfilled' => 1,
                ]);

            $trimCrm->refresh();
            $trimFlatFallback->refresh();
            $trimOutOfWindow->refresh();
            $vehicle2026->refresh();

            // Updated specs (bilingual)
            $this->assertSame('1395 cc (4 Cylinders)', $trimCrm->specs['tech']['engine']);
            $this->assertSame('1395 سي سي (4 سلندر)', $trimCrm->specs['tech']['engine_ar']);
            $this->assertSame('150 HP', $trimCrm->specs['tech']['hp']);
            $this->assertSame('6 Airbags', $trimCrm->specs['safety']['airbags']);
            $this->assertSame('150 HP', $trimFlatFallback->specs['tech']['hp']);

            // Preserved admin manual row & Sales Portal fields
            $this->assertCount(1, collect($trimCrm->specs['tech']['custom_tech'])->where('label', 'VIP Package'));
            $this->assertSame(2_400_000, $trimCrm->price_egp);
            $this->assertTrue($trimCrm->active);
            $this->assertTrue($trimCrm->is_on_hold);
            $this->assertSame(['trims/q2.jpg'], $trimCrm->gallery);
            $this->assertSame('أودي Q2 اس لاين', $trimCrm->name_ar);
            $this->assertTrue($trimFlatFallback->active); // auto-activated because specs arrived & not overridden
            $this->assertFalse($trimFlatFallback->active_manual_override);

            // Out-of-window trim untouched
            $this->assertSame([], $trimOutOfWindow->specs);

            // Engine summary backfilled
            $this->assertSame('1.4L • 150 HP • 8-Speed Automatic', $vehicle2026->engine_summary);

            // Single broadcast with 'Specs synced'
            Event::assertDispatchedTimes(CatalogUpdated::class, 1);
            Event::assertDispatched(CatalogUpdated::class, fn (CatalogUpdated $e): bool => $e->message === 'Specs synced');

            // C) Second identical push is idempotent (0 updates, 0 broadcasts)
            Event::fake([CatalogUpdated::class]);
            $this->withToken('super-secret-push-token')
                ->postJson('/api/sync/specs', ['cars' => $cars])
                ->assertOk()
                ->assertJson([
                    'dry_run' => false,
                    'received' => 4,
                    'matched' => 2,
                    'updated' => 0,
                    'unchanged' => 2,
                    'unmatched' => 1,
                    'skipped_out_of_window' => 1,
                    'engine_summaries_backfilled' => 0,
                ]);
            Event::assertNotDispatched(CatalogUpdated::class);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_specs_sync_auto_manages_active_status_and_respects_manual_overrides(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15));

        try {
            config([
                'services.specs_sync.token' => 'super-secret-push-token',
                'services.specs_sync.translator_driver' => 'none',
            ]);

            $brand = Brand::create(['name' => 'Toyota', 'name_ar' => 'تويوتا', 'active' => true]);
            $vehicle = Vehicle::create([
                'brand_id' => $brand->id,
                'model' => 'Corolla',
                'model_ar' => 'كورولا',
                'year' => 2026,
                'category' => 'Sedan',
                'engine_summary' => '',
                'starting_price_egp' => 1_200_000,
                'active' => true,
            ]);

            // 1) Inactive trim without override receiving non-empty specs -> should become active = true
            $inactiveNoOverride = Trim::create([
                'vehicle_id' => $vehicle->id,
                'external_trim_key' => 'crm:7001',
                'legacy_car_id' => '7001',
                'name' => 'Corolla Active',
                'name_ar' => 'كورولا اكتيف',
                'price_egp' => 1_200_000,
                'active' => false,
                'active_manual_override' => false,
                'specs' => [],
            ]);

            // 2) Active trim without override having empty specs -> should become active = false
            $activeEmptySpecs = Trim::create([
                'vehicle_id' => $vehicle->id,
                'external_trim_key' => 'crm:7002',
                'legacy_car_id' => '7002',
                'name' => 'Corolla Comfort',
                'name_ar' => 'كورولا كومفورت',
                'price_egp' => 1_300_000,
                'active' => true,
                'active_manual_override' => false,
                'specs' => ['tech' => ['custom_tech' => []], 'safety' => ['custom_safety' => []]],
            ]);

            // 3) Manually deactivated trim (simulating admin toggle in Filament) receiving specs -> must stay active = false
            $manuallyDeactivated = Trim::create([
                'vehicle_id' => $vehicle->id,
                'external_trim_key' => 'crm:7003',
                'legacy_car_id' => '7003',
                'name' => 'Corolla Smart',
                'name_ar' => 'كورولا سمارت',
                'price_egp' => 1_400_000,
                'active' => true,
                'specs' => [],
            ]);
            // Admin manually toggles active -> false in Filament
            $manuallyDeactivated->update(['active' => false]);
            $manuallyDeactivated->refresh();
            $this->assertTrue($manuallyDeactivated->active_manual_override);
            $this->assertFalse($manuallyDeactivated->active);

            // 4) Manually activated trim without specs -> must stay active = true
            $manuallyActivated = Trim::create([
                'vehicle_id' => $vehicle->id,
                'external_trim_key' => 'crm:7004',
                'legacy_car_id' => '7004',
                'name' => 'Corolla Elegance',
                'name_ar' => 'كورولا اليجانس',
                'price_egp' => 1_500_000,
                'active' => false,
                'specs' => [],
            ]);
            // Admin manually toggles active -> true in Filament
            $manuallyActivated->update(['active' => true]);
            $manuallyActivated->refresh();
            $this->assertTrue($manuallyActivated->active_manual_override);
            $this->assertTrue($manuallyActivated->active);

            $cars = [
                [
                    'sku' => '7001',
                    'brand_name' => 'Toyota',
                    'model' => 'Corolla',
                    'trim' => 'Corolla Active',
                    'year' => 2026,
                    'specs' => ['engine_capacity' => '1600', 'power' => '120'],
                ],
                [
                    'sku' => '7002',
                    'brand_name' => 'Toyota',
                    'model' => 'Corolla',
                    'trim' => 'Corolla Comfort',
                    'year' => 2026,
                    'specs' => ['engine_capacity' => null, 'power' => '-'],
                ],
                [
                    'sku' => '7003',
                    'brand_name' => 'Toyota',
                    'model' => 'Corolla',
                    'trim' => 'Corolla Smart',
                    'year' => 2026,
                    'specs' => ['engine_capacity' => '1600', 'power' => '120'],
                ],
                [
                    'sku' => '7004',
                    'brand_name' => 'Toyota',
                    'model' => 'Corolla',
                    'trim' => 'Corolla Elegance',
                    'year' => 2026,
                    'specs' => ['engine_capacity' => null, 'power' => null],
                ],
            ];

            Event::fake([CatalogUpdated::class]);

            // 5) dry_run: true makes ZERO changes to active or specs
            $this->withToken('super-secret-push-token')
                ->postJson('/api/sync/specs', ['cars' => $cars, 'dry_run' => true])
                ->assertOk()
                ->assertJson([
                    'dry_run' => true,
                    'matched' => 4,
                    'updated' => 2,
                    'activated' => 1,
                    'deactivated' => 1,
                ]);

            $this->assertFalse($inactiveNoOverride->fresh()->active);
            $this->assertTrue($activeEmptySpecs->fresh()->active);
            $this->assertFalse($manuallyDeactivated->fresh()->active);
            $this->assertTrue($manuallyActivated->fresh()->active);
            Event::assertNotDispatched(CatalogUpdated::class);

            // Live run applies auto-active only where active_manual_override = false
            $this->withToken('super-secret-push-token')
                ->postJson('/api/sync/specs', ['cars' => $cars, 'dry_run' => false])
                ->assertOk()
                ->assertJson([
                    'dry_run' => false,
                    'matched' => 4,
                    'updated' => 2,
                    'activated' => 1,
                    'deactivated' => 1,
                ]);

            $inactiveNoOverride->refresh();
            $activeEmptySpecs->refresh();
            $manuallyDeactivated->refresh();
            $manuallyActivated->refresh();

            // Case 1: Inactive -> active = true, override remains false
            $this->assertTrue($inactiveNoOverride->active);
            $this->assertFalse($inactiveNoOverride->active_manual_override);
            $this->assertTrue($inactiveNoOverride->hasSpecs());

            // Case 2: Active with empty specs -> active = false, override remains false
            $this->assertFalse($activeEmptySpecs->active);
            $this->assertFalse($activeEmptySpecs->active_manual_override);
            $this->assertFalse($activeEmptySpecs->hasSpecs());

            // Case 3: Manually deactivated receiving specs -> specs updated, active stays false
            $this->assertTrue($manuallyDeactivated->hasSpecs());
            $this->assertFalse($manuallyDeactivated->active);
            $this->assertTrue($manuallyDeactivated->active_manual_override);

            // Case 4: Manually activated without specs -> active stays true
            $this->assertFalse($manuallyActivated->hasSpecs());
            $this->assertTrue($manuallyActivated->active);
            $this->assertTrue($manuallyActivated->active_manual_override);

            Event::assertDispatchedTimes(CatalogUpdated::class, 1);

            // Verify catalog:reconcile-active command respects overrides & toggles non-overridden trims
            $extraUnreconciled = Trim::create([
                'vehicle_id' => $vehicle->id,
                'name' => 'Corolla Unreconciled',
                'name_ar' => 'كورولا',
                'price_egp' => 1_600_000,
                'active' => true,
                'active_manual_override' => false,
                'specs' => [],
            ]);

            $this->assertSame(0, Artisan::call('catalog:reconcile-active', ['--dry-run' => true]));
            $this->assertTrue($extraUnreconciled->fresh()->active);

            $this->assertSame(0, Artisan::call('catalog:reconcile-active'));
            $this->assertFalse($extraUnreconciled->fresh()->active);
            $this->assertFalse($extraUnreconciled->fresh()->active_manual_override);
            // Manual overrides still untouched
            $this->assertFalse($manuallyDeactivated->fresh()->active);
            $this->assertTrue($manuallyActivated->fresh()->active);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_push_sync_and_cleanup_migration_exclude_warranty_provider_and_importer(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15));

        try {
            config([
                'services.specs_sync.token' => 'super-secret-push-token',
                'services.specs_sync.translator_driver' => 'none',
            ]);

            $brand = Brand::create(['name' => 'Audi', 'name_ar' => 'أودي', 'active' => true]);
            $vehicle = Vehicle::create([
                'brand_id' => $brand->id,
                'model' => 'Q2',
                'model_ar' => 'Q2',
                'year' => 2026,
                'category' => 'SUV',
                'engine_summary' => '',
                'starting_price_egp' => 2_400_000,
                'active' => true,
            ]);

            // Existing trim seeded with legacy warranty_provider & importer entries across sections
            $trim = Trim::create([
                'vehicle_id' => $vehicle->id,
                'external_trim_key' => 'crm:4072',
                'legacy_car_id' => '4072',
                'name' => 'Audi Q2 Sline',
                'name_ar' => 'أودي Q2',
                'price_egp' => 2_400_000,
                'active' => true,
                'active_manual_override' => false,
                'specs' => [
                    'tech' => [
                        'custom_tech' => [
                            ['source_key' => 'warranty_provider', 'label' => 'Warranty Provider', 'label_ar' => 'منفذ الضمان', 'value' => 'EATC', 'value_ar' => 'EATC'],
                            ['source_key' => 'importer', 'label' => 'Authorized Importer', 'label_ar' => 'الوكيل المستورد', 'value' => 'EATC', 'value_ar' => 'EATC'],
                            ['source_key' => 'origin_country', 'label' => 'Country of Origin', 'label_ar' => 'بلد المنشأ', 'value' => 'Germany', 'value_ar' => 'ألمانيا'],
                            ['label' => 'Warranty Provider', 'label_ar' => 'منفذ الضمان', 'value' => 'Manual Row'],
                        ],
                    ],
                    'safety' => [
                        'custom_safety' => [
                            ['label' => 'Other', 'label_ar' => 'الوكيل المستورد', 'value' => 'Legacy'],
                            ['label' => 'ESP', 'label_ar' => 'ثبات', 'value' => 'Yes'],
                        ],
                    ],
                    'interior' => ['custom_interior' => []],
                    'exterior' => ['custom_exterior' => []],
                ],
            ]);

            // Run cleanup migration directly and verify it strips excluded rows without touching active_manual_override
            $migration = require database_path('migrations/2026_12_14_010000_remove_warranty_provider_and_importer_from_trim_specs.php');
            $migration->up();

            $trim->refresh();
            $this->assertFalse($trim->active_manual_override);
            $this->assertCount(1, $trim->specs['tech']['custom_tech']);
            $this->assertSame('origin_country', $trim->specs['tech']['custom_tech'][0]['source_key']);
            $this->assertCount(1, $trim->specs['safety']['custom_safety']);
            $this->assertSame('ESP', $trim->specs['safety']['custom_safety'][0]['label']);

            // Push payload containing warranty_provider, importer, origin_country, and warranty_duration
            $this->withToken('super-secret-push-token')
                ->postJson('/api/sync/specs', [
                    'cars' => [
                        [
                            'sku' => '4072',
                            'brand_name' => 'Audi',
                            'model' => 'Q2',
                            'trim' => 'Audi Q2 Sline',
                            'year' => 2026,
                            'specs' => [
                                'warranty_duration' => '5 سنوات أو 150 الف كم',
                                'warranty_provider' => 'الشركة المصرية التجارية و أوتوموتيف',
                                'origin_country' => 'المانيا',
                                'importer' => 'الشركة المصرية التجارية و أوتوموتيف',
                                'power' => '150',
                            ],
                        ],
                    ],
                ])
                ->assertOk()
                ->assertJsonPath('updated', 1);

            $trim->refresh();
            $customTech = collect($trim->specs['tech']['custom_tech']);
            $this->assertNotNull($customTech->firstWhere('source_key', 'warranty_duration'));
            $this->assertNotNull($customTech->firstWhere('source_key', 'origin_country'));
            $this->assertNull($customTech->firstWhere('source_key', 'warranty_provider'));
            $this->assertNull($customTech->firstWhere('source_key', 'importer'));
            $this->assertSame('150 HP', $trim->specs['tech']['hp']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_offline_arabic_normalization_and_lighting_translation_with_migration_backfill(): void
    {
        config(['services.specs_sync.translator_driver' => 'none']);
        Http::fake();

        $translator = app(SpecsTranslator::class);

        // Lighting phrases & Arabic normalization (أ/إ/آ -> ا, ة -> ه, ى -> ي, collapsed spaces)
        $this->assertSame('Front & Rear LED', $translator->translatePhrase('ليد اماميه وخلفيه')['en']);
        $this->assertSame('Front & Rear LED', $translator->translatePhrase('ليد   أمامية   وخلفية')['en']);
        $this->assertSame('Front & Rear LED', $translator->translatePhrase('ليد أمامى وخلفى')['en']);
        $this->assertSame('Front & Rear LED', $translator->translatePhrase('أمامية وخلفية ليد')['en']);
        $this->assertSame('Front LED', $translator->translatePhrase('ليد اماميه')['en']);
        $this->assertSame('Front LED', $translator->translatePhrase('ليد أمامي')['en']);
        $this->assertSame('Rear LED', $translator->translatePhrase('ليد خلفيه')['en']);
        $this->assertSame('Rear LED', $translator->translatePhrase('ليد خلفى')['en']);
        $this->assertSame('LED Daytime Running Lights', $translator->translatePhrase('ليد نهاري')['en']);
        $this->assertSame('LED Daytime Running Lights', $translator->translatePhrase('إضاءة نهارية ليد')['en']);
        $this->assertSame('Matrix LED', $translator->translatePhrase('ماتريكس ليد')['en']);
        $this->assertSame('LED', $translator->translatePhrase('ليد')['en']);
        $this->assertSame('Halogen', $translator->translatePhrase('هالوجين')['en']);
        $this->assertSame('Xenon', $translator->translatePhrase('زينون')['en']);
        $this->assertSame('Laser', $translator->translatePhrase('ليزر')['en']);

        // Confirm zero external HTTP calls when driver=none
        Http::assertNothingSent();

        // Confirm migration re-translates existing Arabic-in-English values while keeping *_ar and active_manual_override intact
        $brand = Brand::create(['name' => 'MG', 'name_ar' => 'إم جي', 'active' => true]);
        $vehicle = Vehicle::create([
            'brand_id' => $brand->id,
            'model' => 'ZS',
            'model_ar' => 'ZS',
            'year' => 2026,
            'category' => 'SUV',
            'engine_summary' => '',
            'starting_price_egp' => 1_100_000,
            'active' => true,
        ]);

        $trim = Trim::create([
            'vehicle_id' => $vehicle->id,
            'name' => 'MG ZS Luxury',
            'name_ar' => 'إم جي ZS',
            'price_egp' => 1_100_000,
            'active' => true,
            'active_manual_override' => false,
            'specs' => [
                'tech' => [
                    'transmission' => 'اوتوماتيك - 6 سرعات',
                    'transmission_ar' => 'أوتوماتيك - 6 سرعات',
                    'custom_tech' => [],
                ],
                'safety' => ['custom_safety' => []],
                'interior' => ['custom_interior' => []],
                'exterior' => [
                    'lighting' => 'ليد اماميه وخلفيه',
                    'lighting_ar' => 'ليد اماميه وخلفيه',
                    'custom_exterior' => [
                        [
                            'source_key' => 'lighting_type',
                            'label' => 'Lighting',
                            'label_ar' => 'نوع الإضاءة',
                            'value' => 'ليد أمامية وخلفية',
                            'value_ar' => 'ليد أمامية وخلفية',
                        ],
                    ],
                ],
            ],
        ]);

        $migration = require database_path('migrations/2026_12_14_020000_retranslate_arabic_english_trim_specs.php');
        $migration->up();

        $trim->refresh();
        $this->assertFalse($trim->active_manual_override);
        $this->assertSame('Front & Rear LED', $trim->specs['exterior']['lighting']);
        $this->assertSame('ليد اماميه وخلفيه', $trim->specs['exterior']['lighting_ar']);
        $this->assertSame('Front & Rear LED', $trim->specs['exterior']['custom_exterior'][0]['value']);
        $this->assertSame('ليد أمامية وخلفية', $trim->specs['exterior']['custom_exterior'][0]['value_ar']);
        $this->assertSame('6-Speed Automatic', $trim->specs['tech']['transmission']);
        $this->assertSame('أوتوماتيك - 6 سرعات', $trim->specs['tech']['transmission_ar']);
    }
}
