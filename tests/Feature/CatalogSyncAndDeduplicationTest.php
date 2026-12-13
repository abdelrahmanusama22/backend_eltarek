<?php

namespace Tests\Feature;

use App\Events\CatalogUpdated;
use App\Jobs\RunCatalogSyncJob;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Trim;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogSyncAndDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_official_price_only_with_zero_markup_in_api_and_vehicle_starting_price(): void
    {
        $brand = Brand::create(['name' => 'Toyota', 'name_ar' => 'تويوتا', 'active' => true]);
        $vehicle = Vehicle::create([
            'brand_id' => $brand->id,
            'model' => 'Corolla',
            'model_ar' => 'كورولا',
            'year' => 2026,
            'category' => 'Sedan',
            'starting_price_egp' => 0,
            'active' => true,
        ]);

        $trim = Trim::create([
            'vehicle_id' => $vehicle->id,
            'name' => 'Active',
            'name_ar' => 'اكتيف',
            'price_egp' => 1_200_000,
            'markup_percentage' => 5.0,
            'highlights' => [],
            'specs' => [],
            'metrics' => [],
            'gallery' => [],
            'active' => true,
        ]);

        $vehicle->refresh();
        $this->assertSame(1_200_000, $vehicle->starting_price_egp);

        $api = $trim->toApi();
        $this->assertSame(1_200_000, $api['price_egp']);
        $this->assertSame(1_200_000, $api['official_price_egp']);
        $this->assertSame(1_200_000, $api['executive_price']);
        $this->assertSame(0.0, $api['markup_percentage']);
    }

    public function test_catalog_sync_merges_split_groups_preserves_curated_fields_reconciles_and_does_not_flush_unrelated_cache(): void
    {
        config()->set('services.catalog_sync.url', 'https://portal.test/api/export-catalog');
        config()->set('services.catalog_sync.token', 'secret-export-token');
        config()->set('services.catalog_sync.min_price_egp', 200000);

        Cache::put('health:scheduler_heartbeat', 123456789, 3600);

        $brand = Brand::create([
            'external_brand_id' => 10,
            'name' => 'Hyundai',
            'name_ar' => 'هيونداي مصر',
            'active' => true,
        ]);

        $vehicle = Vehicle::create([
            'brand_id' => $brand->id,
            'external_vehicle_key' => '10:tucson:2026',
            'model' => 'Tucson',
            'model_ar' => 'توسان المحررة',
            'year' => 2026,
            'category' => 'SUV',
            'starting_price_egp' => 1_500_000,
            'active' => true,
        ]);

        $rival = Trim::create([
            'vehicle_id' => $vehicle->id,
            'name' => 'Rival Trim',
            'name_ar' => 'منافس',
            'price_egp' => 1_900_000,
            'highlights' => [],
            'specs' => [],
            'metrics' => [],
            'gallery' => [],
            'active' => true,
        ]);

        // Existing curated trim (currently inactive) — should be reactivated and keep curated fields
        $existingCurated = Trim::create([
            'vehicle_id' => $vehicle->id,
            'legacy_car_id' => 'CRM-100',
            'external_trim_key' => 'crm:CRM-100',
            'name' => 'Tucson Highline',
            'name_ar' => 'توسان هاي لاين المنسقة',
            'price_egp' => 1_700_000,
            'subtitle' => '1.6L Turbo Curated',
            'is_most_popular' => true,
            'has_360_view' => true,
            'view_360_url' => 'https://example.com/360',
            'in_test_drive_fleet' => true,
            'fleet_sort' => 3,
            'booking_deposit' => 50000,
            'suggested_comparison_trim_id' => $rival->id,
            'financing_notes' => 'Curated financing note',
            'highlights' => [['icon' => 'engine', 'label' => 'Turbo', 'label_ar' => 'تيربو']],
            'specs' => ['tech' => ['engine' => '1.6T']],
            'metrics' => ['hp' => ['display' => '180 hp', 'score' => 90]],
            'gallery' => ['vehicles/gallery/curated.jpg'],
            'active' => false,
        ]);

        // Previously synced trim that will disappear from payload — should be deactivated, not deleted
        $staleTrim = Trim::create([
            'vehicle_id' => $vehicle->id,
            'external_trim_key' => 'crm:CRM-OLD',
            'legacy_car_id' => 'CRM-OLD',
            'name' => 'Discontinued Trim',
            'name_ar' => 'قديم',
            'price_egp' => 1_500_000,
            'highlights' => [],
            'specs' => [],
            'metrics' => [],
            'gallery' => [],
            'active' => true,
        ]);

        Http::fake([
            'https://portal.test/api/export-catalog' => Http::response([
                'success' => true,
                'data' => [
                    // Split group 1 (category = SUV, uppercase model)
                    [
                        'brand_id' => 10,
                        'brand_name' => '  Hyundai  ',
                        'model' => '  TUCSON ',
                        'model_ar' => 'TUCSON',
                        'year' => 2026,
                        'category' => 'SUV',
                        'trims' => [
                            [
                                'name' => '  Tucson   Highline ',
                                'crm_id' => 'CRM-100',
                                'price_egp' => 1_850_000,
                                'active' => true,
                            ],
                        ],
                    ],
                    // Split group 2 (category = null, lowercase model) — must merge into same vehicle!
                    [
                        'brand_id' => 10,
                        'brand_name' => 'Hyundai',
                        'model' => 'tucson',
                        'model_ar' => 'tucson',
                        'year' => 2026,
                        'category' => null,
                        'trims' => [
                            [
                                'name' => 'Tucson Base',
                                'crm_id' => null,
                                'price_egp' => 1_650_000,
                                'active' => true,
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        Event::fake([CatalogUpdated::class]);

        $exitCode = Artisan::call('catalog:sync');
        $this->assertSame(0, $exitCode);

        // Verify Bearer token was sent
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer secret-export-token'));

        // Verify split groups merged into a single Vehicle row
        $this->assertSame(1, Vehicle::where('brand_id', $brand->id)->where('year', 2026)->count());

        // Verify curated fields preserved on UPDATE + active updated + official price updated
        $existingCurated->refresh();
        $this->assertTrue($existingCurated->active);
        $this->assertSame(1_850_000, $existingCurated->price_egp);
        $this->assertNotNull($existingCurated->last_synced_at);
        $this->assertSame('توسان هاي لاين المنسقة', $existingCurated->name_ar);
        $this->assertSame('1.6L Turbo Curated', $existingCurated->subtitle);
        $this->assertTrue($existingCurated->is_most_popular);
        $this->assertTrue($existingCurated->has_360_view);
        $this->assertSame('https://example.com/360', $existingCurated->view_360_url);
        $this->assertTrue($existingCurated->in_test_drive_fleet);
        $this->assertSame(3, $existingCurated->fleet_sort);
        $this->assertSame(50000, $existingCurated->booking_deposit);
        $this->assertSame($rival->id, $existingCurated->suggested_comparison_trim_id);
        $this->assertSame('Curated financing note', $existingCurated->financing_notes);
        $this->assertSame(['vehicles/gallery/curated.jpg'], $existingCurated->gallery);

        // Verify code-keyed trim created
        $baseTrim = Trim::where('external_trim_key', 'code:tucson base')->first();
        $this->assertNotNull($baseTrim);
        $this->assertSame($vehicle->id, $baseTrim->vehicle_id);
        $this->assertSame(1_650_000, $baseTrim->price_egp);

        // Verify stale synced trim deactivated without deleting
        $staleTrim->refresh();
        $this->assertFalse($staleTrim->active);
        $this->assertNull($staleTrim->deleted_at);

        // Verify vehicle starting_price_egp is official MIN(price_egp) without markup, and model_ar preserved
        $vehicle->refresh();
        $this->assertSame('توسان المحررة', $vehicle->model_ar);
        $this->assertSame('SUV', $vehicle->category);
        $this->assertSame(1_650_000, $vehicle->starting_price_egp);

        // Verify unrelated cache key survived (no Cache::flush()) and exactly 1 broadcast fired
        $this->assertSame(123456789, Cache::get('health:scheduler_heartbeat'));
        Event::assertDispatchedTimes(CatalogUpdated::class, 1);
    }

    public function test_webhook_verifies_hmac_signature_and_timestamp_replay_window(): void
    {
        Bus::fake();
        config()->set('services.catalog_sync.webhook_secret', 'top-secret-hmac-key');
        config()->set('services.catalog_sync.webhook_replay_window', 300);

        $rawBody = json_encode(['event' => 'catalog.updated']);
        $freshTs = (string) now()->timestamp;
        $validSig = 'sha256='.hash_hmac('sha256', $rawBody, 'top-secret-hmac-key');

        // Missing headers -> 403
        $this->postJson('/api/webhook/trigger-catalog-sync')->assertForbidden();

        // Invalid signature -> 403
        $this->call('POST', '/api/webhook/trigger-catalog-sync', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $freshTs,
            'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256=invalid',
        ], $rawBody)->assertForbidden();

        // Expired timestamp -> 403
        $expiredTs = (string) (now()->timestamp - 600);
        $this->call('POST', '/api/webhook/trigger-catalog-sync', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $expiredTs,
            'HTTP_X_WEBHOOK_SIGNATURE' => $validSig,
        ], $rawBody)->assertForbidden();

        // Valid signature + fresh timestamp -> 202 + dispatches RunCatalogSyncJob
        $this->call('POST', '/api/webhook/trigger-catalog-sync', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $freshTs,
            'HTTP_X_WEBHOOK_SIGNATURE' => $validSig,
        ], $rawBody)->assertStatus(202);

        Bus::assertDispatched(RunCatalogSyncJob::class);
    }

    public function test_deduplicate_command_merges_duplicates_preserves_curated_fields_and_repoints_fks(): void
    {
        $brand = Brand::create(['name' => 'Kia', 'name_ar' => 'كيا', 'active' => true]);

        // Two duplicate vehicles differing by internal whitespace
        $vehicleA = Vehicle::create([
            'brand_id' => $brand->id,
            'model' => 'Sportage',
            'model_ar' => 'سبورتاج',
            'year' => 2026,
            'category' => 'SUV',
            'starting_price_egp' => 1_800_000,
            'active' => true,
        ]);
        $vehicleB = Vehicle::create([
            'brand_id' => $brand->id,
            'model' => 'Sportage  ',
            'model_ar' => '',
            'year' => 2026,
            'category' => 'Other',
            'starting_price_egp' => 1_800_000,
            'active' => true,
        ]);

        // Active trim without gallery
        $activeTrim = Trim::create([
            'vehicle_id' => $vehicleA->id,
            'name' => 'GT-Line',
            'name_ar' => 'GT-Line',
            'price_egp' => 1_800_000,
            'highlights' => [],
            'specs' => [],
            'metrics' => [],
            'gallery' => [],
            'active' => true,
        ]);

        // Inactive duplicate on second vehicle WITH curated gallery + Arabic name
        $inactiveDup = Trim::create([
            'vehicle_id' => $vehicleB->id,
            'name' => 'GT-Line',
            'name_ar' => 'جي تي لاين',
            'price_egp' => 1_800_000,
            'highlights' => [['icon' => 'safety', 'label' => '6 Airbags', 'label_ar' => '6 وسائد']],
            'specs' => [],
            'metrics' => [],
            'gallery' => ['vehicles/gallery/sportage.jpg'],
            'active' => false,
        ]);

        $otherTrim = Trim::create([
            'vehicle_id' => $vehicleA->id,
            'name' => 'Base',
            'name_ar' => 'أساسي',
            'price_egp' => 1_500_000,
            'suggested_comparison_trim_id' => $inactiveDup->id,
            'highlights' => [],
            'specs' => [],
            'metrics' => [],
            'gallery' => [],
            'active' => true,
        ]);

        $user = User::factory()->create();
        $branch = Branch::create([
            'name' => 'Main', 'name_ar' => 'رئيسي', 'address' => 'Addr', 'address_ar' => 'عنوان',
            'phone' => '19022', 'hours' => '9-5', 'hours_ar' => '9-5', 'lat' => 30, 'lng' => 31, 'active' => true,
        ]);

        // Create booking, overlapping favorites, and overlapping compare_items pointing to duplicate
        $bookingId = DB::table('bookings')->insertGetId([
            'user_id' => $user->id,
            'trim_id' => $inactiveDup->id,
            'branch_id' => $branch->id,
            'date' => now()->addDay()->toDateString(),
            'time' => '10:00 AM',
            'status' => 'confirmed',
            'reference' => 'TD-DEDUP-1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('favorites')->insert([
            ['user_id' => $user->id, 'trim_id' => $activeTrim->id, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $user->id, 'trim_id' => $inactiveDup->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('compare_items')->insert([
            ['user_id' => $user->id, 'trim_id' => $activeTrim->id, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $user->id, 'trim_id' => $inactiveDup->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Dry-run must NOT modify anything
        $this->artisan('catalog:deduplicate --dry-run')->assertExitCode(0);
        $this->assertSame(2, Vehicle::count());
        $this->assertSame(3, Trim::count());

        // Apply must merge cleanly
        $this->artisan('catalog:deduplicate --apply')->assertExitCode(0);
        $this->assertSame(1, Vehicle::count());
        $this->assertSame(2, Trim::count());

        $activeTrim->refresh();
        $this->assertSame(['vehicles/gallery/sportage.jpg'], $activeTrim->gallery);
        $this->assertSame('جي تي لاين', $activeTrim->name_ar);
        $this->assertSame($activeTrim->id, (int) DB::table('bookings')->where('id', $bookingId)->value('trim_id'));
        $this->assertSame(1, DB::table('favorites')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('compare_items')->where('user_id', $user->id)->count());
        $this->assertSame($activeTrim->id, $otherTrim->fresh()->suggested_comparison_trim_id);
    }

    public function test_is_on_hold_and_showroom_filter_enforce_published_scope_and_official_price(): void
    {
        $activeBrand = Brand::create(['name' => 'Nissan', 'name_ar' => 'نيسان', 'active' => true]);
        $inactiveBrand = Brand::create(['name' => 'HiddenBrand', 'name_ar' => 'مخفي', 'active' => false]);

        $vehicle = Vehicle::create([
            'brand_id' => $activeBrand->id, 'model' => 'Sunny', 'model_ar' => 'صني',
            'year' => 2026, 'category' => 'Sedan', 'starting_price_egp' => 700_000, 'active' => true,
        ]);
        $hiddenVehicle = Vehicle::create([
            'brand_id' => $inactiveBrand->id, 'model' => 'Ghost', 'model_ar' => 'شبح',
            'year' => 2026, 'category' => 'Sedan', 'starting_price_egp' => 500_000, 'active' => true,
        ]);

        $availableTrim = Trim::create([
            'vehicle_id' => $vehicle->id, 'name' => 'Base', 'name_ar' => 'أساسي',
            'price_egp' => 700_000, 'is_on_hold' => false,
            'highlights' => [], 'specs' => [], 'metrics' => [], 'gallery' => [], 'active' => true,
        ]);
        $heldTrim = Trim::create([
            'vehicle_id' => $vehicle->id, 'name' => 'Held Edition', 'name_ar' => 'موقوف',
            'price_egp' => 650_000, 'is_on_hold' => true,
            'highlights' => [], 'specs' => [], 'metrics' => [], 'gallery' => [], 'active' => true,
        ]);
        Trim::create([
            'vehicle_id' => $hiddenVehicle->id, 'name' => 'Ghost Trim', 'name_ar' => 'شبح',
            'price_egp' => 500_000, 'is_on_hold' => false,
            'highlights' => [], 'specs' => [], 'metrics' => [], 'gallery' => [], 'active' => true,
        ]);

        // Held trim is excluded from published scope and trimDetail
        $this->getJson("/api/v1/trims/{$heldTrim->id}")->assertNotFound();
        $this->getJson("/api/v1/trims/{$availableTrim->id}")
            ->assertOk()
            ->assertJsonPath('data.availability', 'available')
            ->assertJsonPath('data.price_egp', 700_000);

        // Showroom filter hides inactive brands and held trims, and filters cleanly on price_egp
        $response = $this->getJson('/api/v1/showrooms/filter?max_price=700000')->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame($vehicle->id, $response->json('data.0.id'));
        $this->assertCount(1, $response->json('data.0.trims'));
        $this->assertSame($availableTrim->id, $response->json('data.0.trims.0.id'));
    }

    public function test_cleanup_old_vehicles_does_not_force_delete_vehicles_with_inactive_trims(): void
    {
        $brand = Brand::create(['name' => 'MG', 'name_ar' => 'إم جي', 'active' => true]);
        $vehicle = Vehicle::create([
            'brand_id' => $brand->id, 'model' => 'ZS', 'model_ar' => 'زد اس',
            'year' => 2026, 'category' => 'SUV', 'starting_price_egp' => 1_000_000, 'active' => true,
        ]);
        Trim::create([
            'vehicle_id' => $vehicle->id, 'name' => 'Comfort', 'name_ar' => 'كومفورت',
            'price_egp' => 1_000_000, 'active' => false,
            'highlights' => [], 'specs' => [], 'metrics' => [], 'gallery' => [],
        ]);

        // Even though starting_price_egp dropped to 0 when the only trim became inactive,
        // CleanupOldVehicles must NOT force-delete the vehicle or its inactive trim.
        $this->assertSame(0, $vehicle->fresh()->starting_price_egp);

        $this->artisan('app:cleanup-old-vehicles')->assertExitCode(0);

        $this->assertDatabaseHas('vehicles', ['id' => $vehicle->id]);
    }

    public function test_rolling_three_year_window_filters_incoming_years_in_2026_and_purges_2025_on_rollover_to_2027(): void
    {
        config()->set('services.catalog_sync.url', 'https://portal.test/api/export-catalog');
        config()->set('services.catalog_sync.token', 'secret-token');
        config()->set('services.catalog_sync.min_price_egp', 200000);
        config()->set('services.catalog_sync.year_window_past', 1);
        config()->set('services.catalog_sync.year_window_future', 1);

        try {
            // --- Phase 1: Year 2026 -> allowed window is [2025, 2026, 2027] ---
            Carbon::setTestNow(Carbon::create(2026, 6, 15, 2, 0, 0));

            Http::fake([
                'https://portal.test/api/export-catalog' => Http::sequence()
                    ->push([
                        'success' => true,
                        'data' => [
                            [
                                'brand_id' => 1, 'brand_name' => 'Toyota', 'model' => 'Corolla', 'model_ar' => 'Corolla',
                                'year' => 2024, 'category' => 'Sedan',
                                'trims' => [['name' => 'Corolla 2024 Old', 'crm_id' => 'C-2024', 'price_egp' => 1_100_000, 'active' => true]],
                            ],
                            [
                                'brand_id' => 1, 'brand_name' => 'Toyota', 'model' => 'Corolla', 'model_ar' => 'Corolla',
                                'year' => 2025, 'category' => 'Sedan',
                                'trims' => [
                                    ['name' => 'Corolla 2025 Unbooked', 'crm_id' => 'C-2025-A', 'price_egp' => 1_200_000, 'active' => true],
                                ],
                            ],
                            [
                                'brand_id' => 1, 'brand_name' => 'Toyota', 'model' => 'Camry', 'model_ar' => 'Camry',
                                'year' => 2025, 'category' => 'Sedan',
                                'trims' => [
                                    ['name' => 'Camry 2025 Booked', 'crm_id' => 'C-2025-B', 'price_egp' => 1_800_000, 'active' => true],
                                    ['name' => 'Camry 2025 Unbooked Sibling', 'crm_id' => 'C-2025-C', 'price_egp' => 1_900_000, 'active' => true],
                                ],
                            ],
                            [
                                'brand_id' => 1, 'brand_name' => 'Toyota', 'model' => 'Corolla', 'model_ar' => 'Corolla',
                                'year' => 2026, 'category' => 'Sedan',
                                'trims' => [['name' => 'Corolla 2000 CC Active', 'crm_id' => 'C-2026', 'price_egp' => 1_300_000, 'active' => true]],
                            ],
                            [
                                'brand_id' => 1, 'brand_name' => 'Toyota', 'model' => 'Corolla', 'model_ar' => 'Corolla',
                                'year' => 2027, 'category' => 'Sedan',
                                'trims' => [['name' => 'Corolla 2027 Next', 'crm_id' => 'C-2027', 'price_egp' => 1_400_000, 'active' => true]],
                            ],
                            [
                                'brand_id' => 1, 'brand_name' => 'Toyota', 'model' => 'Corolla', 'model_ar' => 'Corolla',
                                'year' => 2028, 'category' => 'Sedan',
                                'trims' => [['name' => 'Corolla 2028 Too Far', 'crm_id' => 'C-2028', 'price_egp' => 1_500_000, 'active' => true]],
                            ],
                        ],
                    ], 200)
                    ->push([
                        'success' => true,
                        'data' => [
                            [
                                'brand_id' => 1, 'brand_name' => 'Toyota', 'model' => 'Corolla', 'model_ar' => 'Corolla',
                                'year' => 2026, 'category' => 'Sedan',
                                'trims' => [['name' => 'Corolla 2000 CC Active', 'crm_id' => 'C-2026', 'price_egp' => 1_320_000, 'active' => true]],
                            ],
                            [
                                'brand_id' => 1, 'brand_name' => 'Toyota', 'model' => 'Corolla', 'model_ar' => 'Corolla',
                                'year' => 2027, 'category' => 'Sedan',
                                'trims' => [['name' => 'Corolla 2027 Next', 'crm_id' => 'C-2027', 'price_egp' => 1_420_000, 'active' => true]],
                            ],
                            [
                                'brand_id' => 1, 'brand_name' => 'Toyota', 'model' => 'Corolla', 'model_ar' => 'Corolla',
                                'year' => 2028, 'category' => 'Sedan',
                                'trims' => [['name' => 'Corolla 2028 New', 'crm_id' => 'C-2028', 'price_egp' => 1_550_000, 'active' => true]],
                            ],
                        ],
                    ], 200),
            ]);

            $this->artisan('catalog:sync')->assertExitCode(0);

            // Verify only 2025, 2026 (including "2000 CC"), and 2027 were synced; 2024 & 2028 were skipped
            $this->assertDatabaseMissing('vehicles', ['year' => 2024]);
            $this->assertDatabaseMissing('vehicles', ['year' => 2028]);
            $this->assertDatabaseHas('vehicles', ['model' => 'Corolla', 'year' => 2025]);
            $this->assertDatabaseHas('vehicles', ['model' => 'Camry', 'year' => 2025]);
            $this->assertDatabaseHas('vehicles', ['model' => 'Corolla', 'year' => 2026]);
            $this->assertDatabaseHas('vehicles', ['model' => 'Corolla', 'year' => 2027]);
            $this->assertDatabaseHas('trims', ['external_trim_key' => 'crm:C-2026']);

            // Attach favorites, compare_items, and suggested_comparison to the unbooked 2025 trim,
            // and attach a historical booking to the booked 2025 Camry trim
            $unbooked2025Trim = Trim::where('external_trim_key', 'crm:C-2025-A')->firstOrFail();
            $booked2025Trim = Trim::where('external_trim_key', 'crm:C-2025-B')->firstOrFail();
            $sibling2025Trim = Trim::where('external_trim_key', 'crm:C-2025-C')->firstOrFail();
            $trim2026 = Trim::where('external_trim_key', 'crm:C-2026')->firstOrFail();

            $trim2026->updateQuietly(['suggested_comparison_trim_id' => $unbooked2025Trim->id]);

            $user = User::factory()->create();
            $branch = Branch::create([
                'name' => 'Cairo', 'name_ar' => 'القاهرة', 'address' => 'Addr', 'address_ar' => 'عنوان',
                'phone' => '19022', 'hours' => '9-5', 'hours_ar' => '9-5', 'lat' => 30, 'lng' => 31, 'active' => true,
            ]);

            DB::table('favorites')->insert([
                'user_id' => $user->id,
                'trim_id' => $unbooked2025Trim->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('compare_items')->insert([
                'user_id' => $user->id,
                'trim_id' => $unbooked2025Trim->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $bookingId = DB::table('bookings')->insertGetId([
                'user_id' => $user->id,
                'trim_id' => $booked2025Trim->id,
                'branch_id' => $branch->id,
                'date' => '2026-06-20',
                'time' => '10:00 AM',
                'status' => 'completed',
                'reference' => 'TD-ROLLOVER-2025',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // --- Phase 2: Roll forward to 2027 -> allowed window becomes [2026, 2027, 2028] ---
            Carbon::setTestNow(Carbon::create(2027, 1, 15, 2, 0, 0));

            $exitCode = Artisan::call('catalog:sync');
            $output = Artisan::output();
            $this->assertSame(0, $exitCode);
            $this->assertStringContainsString('window=2026-2028', $output);
            $this->assertStringContainsString('purged_vehicles=1, purged_trims=2, soft_deleted_booked_vehicles=1, soft_deleted_booked_trims=1', $output);

            // Unbooked 2025 Corolla and its trim must be completely purged (forceDeleted) along with FK references
            $this->assertNull(Vehicle::withTrashed()->where('model', 'Corolla')->where('year', 2025)->first());
            $this->assertNull(Trim::withTrashed()->find($unbooked2025Trim->id));
            $this->assertSame(0, DB::table('favorites')->where('trim_id', $unbooked2025Trim->id)->count());
            $this->assertSame(0, DB::table('compare_items')->where('trim_id', $unbooked2025Trim->id)->count());
            $this->assertNull($trim2026->fresh()->suggested_comparison_trim_id);

            // Unbooked sibling trim on booked 2025 Camry is purged, while booked trim + vehicle are deactivated & soft-deleted
            $this->assertNull(Trim::withTrashed()->find($sibling2025Trim->id));

            $bookedTrimAfter = Trim::withTrashed()->find($booked2025Trim->id);
            $this->assertNotNull($bookedTrimAfter);
            $this->assertFalse($bookedTrimAfter->active);
            $this->assertTrue($bookedTrimAfter->trashed());

            $bookedVehicleAfter = Vehicle::withTrashed()->where('model', 'Camry')->where('year', 2025)->first();
            $this->assertNotNull($bookedVehicleAfter);
            $this->assertFalse($bookedVehicleAfter->active);
            $this->assertTrue($bookedVehicleAfter->trashed());

            // Historical booking remains completely intact
            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'trim_id' => $booked2025Trim->id]);

            // 2026, 2027, 2028 are all present and active
            $this->assertDatabaseHas('vehicles', ['model' => 'Corolla', 'year' => 2026, 'active' => true]);
            $this->assertDatabaseHas('vehicles', ['model' => 'Corolla', 'year' => 2027, 'active' => true]);
            $this->assertDatabaseHas('vehicles', ['model' => 'Corolla', 'year' => 2028, 'active' => true]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
