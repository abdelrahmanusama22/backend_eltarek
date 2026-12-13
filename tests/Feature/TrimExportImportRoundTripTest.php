<?php

namespace Tests\Feature;

use App\Filament\Actions\ExcelImportAction;
use App\Filament\Exports\TrimExporter;
use App\Filament\Imports\TrimImporter;
use App\Filament\Resources\Trims\Pages\ListTrims;
use App\Models\Brand;
use App\Models\Trim;
use App\Models\User;
use App\Models\Vehicle;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Models\Import;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use League\Csv\Reader as CsvReader;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TrimExportImportRoundTripTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config()->set('queue.default', 'sync');
    }

    private function actingAsSuperAdmin(): User
    {
        $role = Role::findOrCreate('super_admin', 'web');
        $admin = User::factory()->create(['is_admin' => true]);
        $admin->assignRole($role);
        $this->actingAs($admin);

        return $admin;
    }

    private function seedTwoTrims(): array
    {
        $brand = Brand::create([
            'name' => 'Audi',
            'name_ar' => 'أودي',
            'active' => true,
        ]);

        $vehicle = Vehicle::create([
            'brand_id' => $brand->id,
            'model' => 'A3',
            'model_ar' => 'A3',
            'year' => 2026,
            'category' => 'Sedan',
            'starting_price_egp' => 2_500_000,
            'engine_summary' => '1.4L Turbo',
            'active' => true,
        ]);

        $trim1 = Trim::create([
            'vehicle_id' => $vehicle->id,
            'external_trim_key' => 'crm:CRM-AUDI-1',
            'legacy_car_id' => 'CRM-AUDI-1',
            'name' => 'A3 S-Line',
            'name_ar' => 'إيه 3 إس لاين',
            'price_egp' => 2_500_000,
            'is_on_hold' => false,
            'colors' => 'Black, White',
            'subtitle' => '1.4L Turbo S-Line',
            'highlights' => [['icon' => 'engine', 'label' => '1.4T', 'label_ar' => '1.4 تيربو']],
            'specs' => ['tech' => ['engine' => '1.4L Turbo']],
            'metrics' => ['hp' => ['display' => '150 hp', 'score' => 85]],
            'gallery' => ['vehicles/gallery/a3.jpg'],
            'active' => true,
        ]);

        $trim2 = Trim::create([
            'vehicle_id' => $vehicle->id,
            'external_trim_key' => 'crm:CRM-AUDI-2',
            'legacy_car_id' => 'CRM-AUDI-2',
            'name' => 'A3 Advanced',
            'name_ar' => 'إيه 3 أدفانسد',
            'price_egp' => 2_300_000,
            'is_on_hold' => false,
            'highlights' => [],
            'specs' => [],
            'metrics' => [],
            'gallery' => [],
            'active' => true,
        ]);

        return [$brand, $vehicle, $trim1, $trim2];
    }

    public function test_trims_table_renders_year_without_thousands_separator_and_exports_only_selected_trim_in_sync_mode(): void
    {
        Storage::fake('local');
        $admin = $this->actingAsSuperAdmin();
        [, , $trim1, $trim2] = $this->seedTwoTrims();

        // 1. Verify Year renders as "2026" and NOT "2,026"
        $component = Livewire::test(ListTrims::class)
            ->assertSuccessful()
            ->assertSee('2026')
            ->assertDontSee('2,026');

        // 2. Trigger ExportBulkAction for ONLY $trim1 (single selected row)
        $component->callTableBulkAction('export', [$trim1])
            ->assertHasNoTableBulkActionErrors();

        $export = Export::latest('id')->first();
        $this->assertNotNull($export);
        $this->assertSame(1, $export->total_rows);
        $this->assertSame(1, $export->successful_rows);
        $this->assertNotNull($export->completed_at);

        // Verify CSV chunks, XLSX file, and both signed download routes work in sync mode
        $headersCsvPath = $export->getFileDirectory().DIRECTORY_SEPARATOR.'headers.csv';
        $xlsxRelativePath = $export->getFileDirectory().DIRECTORY_SEPARATOR.$export->file_name.'.xlsx';
        $disk = $export->getFileDisk();
        $this->assertTrue($disk->exists($headersCsvPath), 'Expected CSV headers file to exist.');
        $this->assertTrue($disk->exists($xlsxRelativePath), 'Expected XLSX export file to exist.');

        $csvDownloadUrl = URL::signedRoute('filament.exports.download', ['authGuard' => 'web', 'export' => $export, 'format' => ExportFormat::Csv], absolute: false);
        $xlsxDownloadUrl = URL::signedRoute('filament.exports.download', ['authGuard' => 'web', 'export' => $export, 'format' => ExportFormat::Xlsx], absolute: false);
        $this->actingAs($admin, 'web')->get($csvDownloadUrl)->assertOk();
        $this->actingAs($admin, 'web')->get($xlsxDownloadUrl)->assertOk();

        // Inspect XLSX rows: must contain ONLY $trim1 (never $trim2) and no markup/executive columns
        $xlsxAbsPath = $disk->path($xlsxRelativePath);
        $reader = new XlsxReader;
        $reader->open($xlsxAbsPath);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();

        $this->assertCount(2, $rows); // 1 header + 1 selected trim row
        $headers = $rows[0];
        $this->assertContains('External Trim Key', $headers);
        $this->assertContains('Official Price EGP', $headers);
        $this->assertNotContains('Markup %', $headers);
        $this->assertNotContains('Executive Price EGP', $headers);

        $rowAssoc = array_combine($headers, $rows[1]);
        $this->assertSame((string) $trim1->id, (string) $rowAssoc['ID']);
        $this->assertSame('A3 S-Line', $rowAssoc['Trim Name']);
        $this->assertSame('crm:CRM-AUDI-1', $rowAssoc['External Trim Key']);
        $this->assertNotSame('A3 Advanced', $rowAssoc['Trim Name']);

        // Verify TrimExporter headers auto-map 100% to TrimImporter columns
        $normalizedHeaders = array_map(ExcelImportAction::normalizeHeader(...), $headers);
        $headerLookup = array_combine($normalizedHeaders, $headers);

        $autoMap = [];
        foreach (TrimImporter::getColumns() as $column) {
            $guesses = array_map(ExcelImportAction::normalizeHeader(...), $column->getGuesses());
            $match = Arr::first(array_intersect($normalizedHeaders, $guesses));
            $autoMap[$column->getName()] = $match !== null ? $headerLookup[$match] : null;
        }

        $this->assertSame('ID', $autoMap['id']);
        $this->assertSame('Brand', $autoMap['vehicle_brand_name']);
        $this->assertSame('Model', $autoMap['vehicle_model']);
        $this->assertSame('Year', $autoMap['year']);
        $this->assertSame('External Trim Key', $autoMap['external_trim_key']);
        $this->assertSame('Legacy Car ID', $autoMap['legacy_car_id']);
        $this->assertSame('Trim Name', $autoMap['name']);
        $this->assertSame('Official Price EGP', $autoMap['price_egp']);
        $this->assertSame('Hold Status', $autoMap['is_on_hold']);
        $this->assertSame('Active', $autoMap['active']);
    }

    public function test_xlsx_reimport_updates_existing_trim_parses_commas_preserves_curated_fields_and_prevents_duplicates(): void
    {
        $admin = $this->actingAsSuperAdmin();
        [, $vehicle, $trim1, $trim2] = $this->seedTwoTrims();

        // Soft-delete $trim2 to verify withTrashed() matching restores and updates instead of duplicating
        $trim2->delete();

        // Build an .xlsx file mimicking an edited Excel export:
        //  - Row 1: matches $trim1 by External Trim Key (no ID), comma-formatted price "2,525,000" & year "2,026",
        //           and BLANK curated fields (Trim Name AR, Specifications, Highlights, Metrics, Active)
        //  - Row 2: matches soft-deleted $trim2 by normalized Brand+Model+Year+Trim Name with extra double spaces
        $tmpBase = tempnam(sys_get_temp_dir(), 'trim-roundtrip-');
        $xlsxPath = $tmpBase.'.xlsx';
        @unlink($tmpBase);

        $writer = new XlsxWriter;
        $writer->openToFile($xlsxPath);
        $writer->addRow(Row::fromValues([
            'ID', 'Brand', 'Model', 'Year', 'External Trim Key', 'Legacy Car ID',
            'Trim Name', 'Trim Name AR', 'Official Price EGP', 'Hold Status', 'Active',
            'Specifications', 'Highlights', 'Metrics',
        ]));
        $writer->addRow(Row::fromValues([
            '', 'Audi', 'A3', '2,026', 'crm:CRM-AUDI-1', 'CRM-AUDI-1',
            'A3 S-Line', '', '2,525,000', 'No', '',
            '', '', '',
        ]));
        $writer->addRow(Row::fromValues([
            '', '  Audi ', ' A3  ', '2,026', '', '',
            'A3   Advanced', '', '2,350,000', 'No', 'Yes',
            '', '', '',
        ]));
        $writer->close();

        $tmpDisk = FileUploadConfiguration::disk();
        Storage::fake($tmpDisk);
        $tmpDir = FileUploadConfiguration::directory();
        $tmpFileName = 'roundtrip-trims-'.uniqid().'.xlsx';
        $tmpRelPath = trim($tmpDir, '/').'/'.$tmpFileName;

        try {
            // Convert via ExcelImportAction::getUploadedFileStream() (tests real OpenSpout XLSX->CSV path)
            Storage::disk($tmpDisk)->put($tmpRelPath, file_get_contents($xlsxPath));
            $uploaded = TemporaryUploadedFile::createFromLivewire($tmpFileName);
            $action = ExcelImportAction::make('import')->importer(TrimImporter::class);
            $stream = $action->getUploadedFileStream($uploaded);
            $this->assertIsResource($stream);

            $csvReader = CsvReader::from($stream);
            $csvReader->setHeaderOffset(0);
            $headers = $csvReader->getHeader();

            // Auto-map headers identically to ExcelImportAction
            $normalizedHeaders = array_map(ExcelImportAction::normalizeHeader(...), $headers);
            $headerLookup = array_combine($normalizedHeaders, $headers);
            $columnMap = array_reduce(TrimImporter::getColumns(), function (array $carry, ImportColumn $column) use ($normalizedHeaders, $headerLookup) {
                $guesses = array_map(ExcelImportAction::normalizeHeader(...), $column->getGuesses());
                $match = Arr::first(array_intersect($normalizedHeaders, $guesses));
                $carry[$column->getName()] = $match !== null ? $headerLookup[$match] : null;

                return $carry;
            }, []);

            $import = new Import;
            $import->user()->associate($admin);
            $import->file_name = 'trims.xlsx';
            $import->file_path = $xlsxPath;
            $import->importer = TrimImporter::class;
            $import->total_rows = 2;
            $import->save();

            $importer = new TrimImporter($import, $columnMap, []);
            foreach ($csvReader->getRecords() as $recordRow) {
                $importer($recordRow);
            }
            fclose($stream);

            // Assert ZERO duplicates created
            $this->assertSame(2, Trim::withTrashed()->count());
            $this->assertSame(1, Vehicle::withTrashed()->count());

            // Assert $trim1 updated price cleanly and preserved ALL curated fields despite blank Excel cells
            $trim1->refresh();
            $this->assertSame(2_525_000, $trim1->price_egp);
            $this->assertSame(0.0, (float) $trim1->markup_percentage);
            $this->assertTrue($trim1->active);
            $this->assertSame('إيه 3 إس لاين', $trim1->name_ar);
            $this->assertSame(['vehicles/gallery/a3.jpg'], $trim1->gallery);
            $this->assertSame(['tech' => ['engine' => '1.4L Turbo']], $trim1->specs);
            $this->assertSame([['icon' => 'engine', 'label' => '1.4T', 'label_ar' => '1.4 تيربو']], $trim1->highlights);
            $this->assertSame(['hp' => ['display' => '150 hp', 'score' => 85]], $trim1->metrics);

            // Assert soft-deleted $trim2 was restored and updated without duplicating
            $trim2->refresh();
            $this->assertFalse($trim2->trashed());
            $this->assertTrue($trim2->active);
            $this->assertSame(2_350_000, $trim2->price_egp);

            // Assert vehicle starting_price_egp reflects official MIN(price_egp) with zero markup
            $vehicle->refresh();
            $this->assertSame(2026, (int) $vehicle->year);
            $this->assertSame(2_350_000, $vehicle->starting_price_egp);
        } finally {
            @unlink($xlsxPath);
            @unlink($xlsxPath.'.csv');
            Storage::disk($tmpDisk)->delete($tmpRelPath);
            Storage::disk($tmpDisk)->delete($tmpRelPath.'.csv');
        }
    }
}
