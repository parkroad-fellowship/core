<?php

use App\Enums\PRFProcessingStatus;
use App\Filament\Pages\ImportWorkbook;
use App\Jobs\LedgerImport\ImportWorkbookJob;
use App\Models\LedgerImport;
use App\Notifications\LedgerImport\LedgerImportCompletedNotification;
use App\Services\Finance\WorkbookImporter;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    config(['filesystems.default' => 'azure']);
    Storage::fake('azure');
    Notification::fake();

    Filament::setCurrentPanel('admin');
    $this->treasurer = tenantUser(tenant(), ['treasurer']);
    $this->actingAs($this->treasurer);
});

function uploadedImport(PRFProcessingStatus $status): LedgerImport
{
    $path = LedgerImport::directory() . '/' . fake()->uuid() . '.xlsx';
    LedgerImport::disk()->put($path, 'workbook');

    return LedgerImport::factory()->create([
        'file_path' => $path,
        'status' => $status,
        'imported_by' => test()->treasurer->id,
    ]);
}

/**
 * The command runs each tenant and leaves tenancy ended, so put the test's tenant back.
 */
function pruneImports(): void
{
    $tenant = tenant();
    Artisan::call('prf:finance:prune-imports');
    initTenancy($tenant);
}

it('stores an upload on the durable disk in the tenant folder', function () {
    Livewire::test(ImportWorkbook::class)
        ->callAction('upload', [
            'file' => UploadedFile::fake()->create(
                'cashbook.xlsx',
                10,
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ),
            'year' => 2026,
        ])
        ->assertHasNoActionErrors();

    $import = LedgerImport::query()->sole();

    expect($import->file_path)->toStartWith('finance-imports/' . tenant()->getTenantKey() . '/');
    Storage::disk('azure')->assertExists($import->file_path);
});

it('says an upload not started within 24 hours is removed', function () {
    Livewire::test(ImportWorkbook::class)->assertSee('Start the import within 24 hours or the upload is removed');
});

it('tells the uploader when an unstarted upload is pruned', function () {
    $import = uploadedImport(PRFProcessingStatus::PENDING);

    $this->travel(25)->hours();
    pruneImports();

    expect($import->fresh()->status)->toBe(PRFProcessingStatus::FAILED);
    Storage::disk('azure')->assertMissing($import->file_path);
    Notification::assertSentTo($this->treasurer, LedgerImportCompletedNotification::class);
});

it('marks an import that died as failed with the reason and deletes the file', function () {
    $import = uploadedImport(PRFProcessingStatus::PROCESSING);

    new ImportWorkbookJob($import)->failed(new RuntimeException('The job has timed out.'));

    expect($import->fresh()->status)
        ->toBe(PRFProcessingStatus::FAILED)
        ->and($import->fresh()->error)
        ->toContain('The job has timed out.');
    Storage::disk('azure')->assertMissing($import->file_path);
    Notification::assertSentTo($this->treasurer, LedgerImportCompletedNotification::class);
});

it('prunes an import still processing after 6 hours, and leaves a younger one', function () {
    $stuck = uploadedImport(PRFProcessingStatus::PROCESSING);
    $this->travel(5)->hours();
    $running = uploadedImport(PRFProcessingStatus::PROCESSING);
    $this->travel(2)->hours();

    pruneImports();

    expect($stuck->fresh()->status)
        ->toBe(PRFProcessingStatus::FAILED)
        ->and($running->fresh()->status)
        ->toBe(PRFProcessingStatus::PROCESSING);
    Storage::disk('azure')->assertMissing($stuck->file_path);
    Storage::disk('azure')->assertExists($running->file_path);
});

it('leaves room for lesson media in the global upload limit', function () {
    expect(config('livewire.temporary_file_upload.rules'))->toContain('max:102400');
});

it('does not abandon an import whose status has moved on', function () {
    $import = uploadedImport(PRFProcessingStatus::PENDING);
    LedgerImport::query()->whereKey($import->id)->update(['status' => PRFProcessingStatus::PROCESSING]);

    $import->abandon('The upload expired.');

    expect($import->fresh()->status)->toBe(PRFProcessingStatus::PROCESSING);
    Storage::disk('azure')->assertExists($import->file_path);
    Notification::assertNothingSent();
});

it('does not abandon an import a worker started after it was read', function () {
    $import = uploadedImport(PRFProcessingStatus::PROCESSING);
    $this->travel(7)->hours();
    $stale = $import->fresh();
    $import->fresh()->touch();

    $stale->abandon('The import did not finish within 6 hours.');

    expect($import->fresh()->status)->toBe(PRFProcessingStatus::PROCESSING);
    Storage::disk('azure')->assertExists($import->file_path);
});

it('touches the import when the job starts it', function () {
    $import = uploadedImport(PRFProcessingStatus::PROCESSING);
    $this->travel(5)->hours();

    $this
        ->mock(WorkbookImporter::class)
        ->shouldReceive('import')
        ->once()
        ->andReturnUsing(function () use ($import): array {
            expect($import->fresh()->updated_at->isAfter(now()->subMinute()))->toBeTrue();

            return [];
        });

    ImportWorkbookJob::dispatchSync($import);
});
