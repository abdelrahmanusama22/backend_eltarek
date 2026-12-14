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
            $this->assertFalse($trimFlatFallback->active); // untouched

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
}
