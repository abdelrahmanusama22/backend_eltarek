<?php

namespace App\Filament\Actions;

use Filament\Actions\ImportAction;
use Filament\Actions\Imports\ImportColumn;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Csv\Reader as CsvReader;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\CSV\Writer;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ExcelImportAction extends ImportAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->schema(fn (ExcelImportAction $action): array => array_merge([
            FileUpload::make('file')
                ->label(__('filament-actions::import.modal.form.file.label'))
                ->placeholder(__('filament-actions::import.modal.form.file.placeholder'))
                ->acceptedFileTypes([
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.ms-excel',
                    'application/vnd.ms-excel.sheet.macroEnabled.12',
                    'text/csv',
                    'text/x-csv',
                    'application/csv',
                    'application/x-csv',
                    'text/comma-separated-values',
                    'text/x-comma-separated-values',
                    'text/plain',
                ])
                ->rules($action->getFileValidationRules())
                ->afterStateUpdated(function (FileUpload $component, Component $livewire, Set $set, ?TemporaryUploadedFile $state) use ($action): void {
                    if (! $state instanceof TemporaryUploadedFile) {
                        return;
                    }

                    try {
                        $livewire->validateOnly($component->getStatePath());
                    } catch (ValidationException $exception) {
                        $component->state([]);
                        throw $exception;
                    }

                    $csvColumns = $this->readHeadersFromFile($state, $action);

                    if (empty($csvColumns)) {
                        return;
                    }

                    $normalizedToOriginal = [];
                    foreach ($csvColumns as $header) {
                        $normalized = self::normalizeHeader($header);
                        if ($normalized !== '' && ! isset($normalizedToOriginal[$normalized])) {
                            $normalizedToOriginal[$normalized] = $header;
                        }
                    }
                    $normalizedValues = array_keys($normalizedToOriginal);

                    $set('columnMap', array_reduce($action->getImporter()::getColumns(), function (array $carry, ImportColumn $column) use ($normalizedToOriginal, $normalizedValues) {
                        $normalizedGuesses = array_map(self::normalizeHeader(...), $column->getGuesses());
                        $matched = Arr::first(array_intersect($normalizedValues, $normalizedGuesses));
                        $carry[$column->getName()] = $matched !== null ? $normalizedToOriginal[$matched] : null;

                        return $carry;
                    }, []));
                })
                ->storeFiles(false)
                ->visibility('private')
                ->required()
                ->hiddenLabel(),
            Fieldset::make(__('filament-actions::import.modal.form.columns.label'))
                ->columns(1)
                ->inlineLabel()
                ->schema(function (Get $get) use ($action): array {
                    $csvFile = $get('file');

                    if (! $csvFile instanceof TemporaryUploadedFile) {
                        return [];
                    }

                    $csvColumns = $this->readHeadersFromFile($csvFile, $action);

                    if (empty($csvColumns)) {
                        return [];
                    }

                    $csvColumnOptions = array_combine($csvColumns, $csvColumns);

                    return array_map(
                        fn (ImportColumn $column): Select => $column->getSelect()->options($csvColumnOptions),
                        $action->getImporter()::getColumns(),
                    );
                })
                ->statePath('columnMap')
                ->visible(fn (Get $get): bool => $get('file') instanceof TemporaryUploadedFile),
        ], $action->getImporter()::getOptionsFormComponents()));
    }

    /**
     * @return list<string>
     */
    private function readHeadersFromFile(TemporaryUploadedFile $file, ExcelImportAction $action): array
    {
        $csvStream = $this->getUploadedFileStream($file);

        if (! $csvStream) {
            return [];
        }

        try {
            $csvReader = CsvReader::from($csvStream);

            if (filled($csvDelimiter = $this->getCsvDelimiter($csvReader))) {
                $csvReader->setDelimiter($csvDelimiter);
            }

            $csvReader->setHeaderOffset($action->getHeaderOffset() ?? 0);

            return array_values($csvReader->getHeader());
        } finally {
            if (is_resource($csvStream)) {
                fclose($csvStream);
            }
        }
    }

    public static function normalizeHeader(string $header): string
    {
        $withoutBom = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;

        return Str::lower(Str::squish($withoutBom));
    }

    public function getUploadedFileStream(TemporaryUploadedFile $file)
    {
        set_time_limit(0);
        ini_set('memory_limit', '-1');

        $path = $file->getRealPath() ?: $file->path();
        $extension = strtolower(
            pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION)
            ?: pathinfo($file->getFilename(), PATHINFO_EXTENSION)
            ?: pathinfo((string) $path, PATHINFO_EXTENSION)
        );

        if (in_array($extension, ['xls', 'xlsx'], true)) {
            $csvPath = $path.'.csv';

            if (! file_exists($csvPath)) {
                try {
                    if ($extension === 'xlsx' && class_exists(Reader::class)) {
                        $reader = new Reader;
                        $reader->open($path);

                        $writer = new Writer;
                        $writer->openToFile($csvPath);

                        foreach ($reader->getSheetIterator() as $sheet) {
                            foreach ($sheet->getRowIterator() as $row) {
                                $values = array_map(static function (mixed $cell): string {
                                    if ($cell === null) {
                                        return '';
                                    }
                                    if ($cell instanceof \DateTimeInterface) {
                                        return $cell->format('Y-m-d H:i:s');
                                    }
                                    if (is_bool($cell)) {
                                        return $cell ? '1' : '0';
                                    }

                                    return (string) $cell;
                                }, $row->toArray());

                                $writer->addRow(Row::fromValues($values));
                            }
                            break; // Only read the first sheet
                        }

                        $writer->close();
                        $reader->close();
                    } else {
                        $spreadsheet = IOFactory::load($path);
                        $writer = IOFactory::createWriter($spreadsheet, 'Csv');
                        $writer->setUseBOM(false);
                        $writer->save($csvPath);
                    }
                } catch (\Throwable $e) {
                    Log::error('ExcelImportAction Conversion Error: '.$e->getMessage(), [
                        'file' => $path,
                        'exception' => $e,
                    ]);
                    throw $e;
                }
            }

            return fopen($csvPath, 'r');
        }

        return parent::getUploadedFileStream($file);
    }

    public function getFileValidationRules(): array
    {
        $rules = parent::getFileValidationRules();

        foreach ($rules as $key => $rule) {
            if (is_string($rule) && str_starts_with($rule, 'extensions:')) {
                unset($rules[$key]);
            }
            if (is_string($rule) && str_starts_with($rule, 'mimetypes:')) {
                unset($rules[$key]);
            }
        }

        return array_values($rules);
    }
}
