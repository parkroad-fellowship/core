<?php

use App\Exports\AccountingEvent\Export;
use App\Helpers\Utils;
use App\Http\Controllers\AppLinkController;
use App\Models\FinancialReport;
use App\Models\LedgerEntry;
use App\Models\Mission;
use App\Models\MissionWrapped;
use App\Models\Payment;
use App\Models\Transcript;
use App\Services\Finance\ReceiptDocument;
use App\Services\Souls\SoulTotals;
use App\Settings\TenantSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Maatwebsite\Excel\Facades\Excel;
use Stancl\Tenancy\Middleware\InitializeTenancyByPath;

Route::redirect('/', '/admin');
Route::redirect('/dashboard', '/admin');
// Route::middleware([
//     'auth:sanctum',
//     config('jetstream.auth_session'),
//     'verified',
// ])->group(function () {
//     Route::get('/dashboard', function () {
//         return view('dashboard');
//     })->name('dashboard');
// });

Route::get('/payments/success', function (Request $request) {
    $data = $request->all();

    if (!Arr::has($data, 'reference')) {
        return view('payments.failed');
    }

    $payment = Payment::query()->where('reference', $data['reference'])->with('paymentType', 'member')->first();

    if (!$payment) {
        return view('payments.failed');
    }

    return view('payments.success', ['payment' => $payment]);
})->name('payments.success');

// Public member pledge page. No authentication required.
Route::get('/pledges', function () {
    return view('pledges');
})->name('pledges.page');
Route::get('/pledge', function () {
    return view('pledges');
})->name('pledge.page');

// Givers open their receipt from the link in their SMS/WhatsApp/email. Signed, no sign-in.
Route::get('/receipts/{tenant}/{ulid}', function (string $ulid, ReceiptDocument $receipts) {
    $entry = LedgerEntry::query()->where('ulid', $ulid)->whereNotNull('receipt_number')->firstOrFail();

    return response($receipts->pdf($entry), 200, [
        'Content-Type' => 'application/pdf',
        'Content-Disposition' => 'inline; filename="' . $receipts->filename($entry) . '"',
    ]);
})->middleware([InitializeTenancyByPath::class, 'signed', 'throttle:60,1'])->name('receipts.show');

// Share links for a recording and its transcript. Signed without expiry; each visit gets a short-lived file link.
Route::get('/transcripts/{tenant}/{ulid}/{file}', function (string $ulid, string $file) {
    $transcript = Transcript::query()->where('ulid', $ulid)->firstOrFail();
    $media = $file === 'audio' ? $transcript->media : $transcript->textFile;

    // Deleting the session, question or event revokes its links.
    abort_if($media === null || $transcript->transcriptable === null, 404);

    return redirect()->away(
        $media->disk === 'azure'
            ? Utils::convertAzureURLToMediaURL($media->getTemporaryUrl(now()->addMinutes(30)))
            : $media->getUrl(),
    );
})
    ->whereIn('file', ['audio', 'text'])
    ->middleware([InitializeTenancyByPath::class, 'signed', 'throttle:60,1'])
    ->name('transcripts.file');

// Generated finance workbooks, linked from the API and the ready notification. Short-lived signature.
Route::get('/financial-reports/{tenant}/{ulid}', function (string $ulid) {
    $report = FinancialReport::query()->where('ulid', $ulid)->firstOrFail();

    abort_unless($report->isReady() && $report->fileExists(), 404);

    return FinancialReport::disk()->download((string) $report->file_path, $report->downloadName());
})->middleware([InitializeTenancyByPath::class, 'signed', 'throttle:60,1'])->name('financial-reports.download');

// A member's Wrapped, shared with supporters. Signed without expiry, no sign-in; only the stored version is read.
Route::get('/wrapped/{tenant}/{ulid}', function (string $ulid) {
    $wrapped = MissionWrapped::query()->where('ulid', $ulid)->firstOrFail();
    $data = $wrapped->wrappedData();

    abort_unless($wrapped->isReady() && $data !== null, 404);

    $settings = TenantSettings::fromCurrentTenant();

    return response()->view(
        'prf.wrapped.show',
        [
            'story' => $data->supporterSafe(),
            'narrative' => $wrapped->narrative,
            'organisation' => $settings->organizationName,
            'logo' => $settings->embeddableLogo(),
            'pdfURL' => $wrapped->pdfURL(),
        ],
        // The URL carries the signature, so it is not passed on to whoever hosts the logo.
        headers: ['X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'],
    );
})->middleware([InitializeTenancyByPath::class, 'signed', 'throttle:60,1'])->name('wrapped.show');

Route::get('/wrapped/{tenant}/{ulid}/pdf', function (string $ulid) {
    $wrapped = MissionWrapped::query()->where('ulid', $ulid)->firstOrFail();

    abort_unless($wrapped->isReady() && MissionWrapped::disk()->exists((string) $wrapped->file_path), 404);

    return response((string) MissionWrapped::disk()->get((string) $wrapped->file_path), 200, [
        'Content-Type' => 'application/pdf',
        'Content-Disposition' => 'inline; filename="missions-wrapped-' . $wrapped->year . '.pdf"',
        'X-Robots-Tag' => 'noindex, nofollow',
    ]);
})->middleware([InitializeTenancyByPath::class, 'signed', 'throttle:60,1'])->name('wrapped.pdf');

// App links. The two well-known files let phones open `/open/…` in the apps; the page is the fallback.
Route::get('/.well-known/assetlinks.json', [AppLinkController::class, 'assetLinks'])->name('app-links.asset-links');
Route::get('/.well-known/apple-app-site-association', [AppLinkController::class, 'appleAssociation'])->name(
    'app-links.apple-association',
);
Route::get('/open/{app}/{tenant?}/{kind?}/{ulid?}', [AppLinkController::class, 'show'])->middleware(
    'throttle:60,1',
)->name('app-links.open');

require __DIR__ . '/socialstream.php';

Route::group([
    'prefix' => 'reports',
    'middleware' => ['signed', 'auth'],
    'as' => 'reports.',
], function () {
    Route::get('/missions/{missionUlid}/report', function (Request $request, string $missionUlid) {
        $mission = Mission::query()
            ->with([
                'schoolTerm',
                'missionType',
                'school',
                'school.schoolContacts',
                'school.schoolContacts.contactType',
                'missionSubscriptions',
                'missionSubscriptions.member',
                'souls',
                'souls.classGroup',
                'weatherForecasts',
                'missionSessions',
                'missionSessions.facilitator',
                'missionSessions.speaker',
                'missionSessions.classGroup',
                'debriefNotes',
                'missionQuestions',
                // Accounting & Financial data
                'accountingEvent',
                'accountingEvent.allocationEntries',
                'accountingEvent.allocationEntries.expenseCategory',
                'accountingEvent.allocationEntries.member',
                'accountingEvent.requisitions',
                'accountingEvent.requisitions.member',
                'accountingEvent.requisitions.approvedBy',
                'accountingEvent.requisitions.requisitionItems',
                'accountingEvent.requisitions.requisitionItems.expenseCategory',
                'accountingEvent.refunds',
                'offlineMembers',
            ])
            ->whereUlid($missionUlid)
            ->firstOrFail();

        // For preview mode (HTML view)
        if ($request->has('preview')) {
            return view('prf.reports.mission-pdf', [
                'mission' => $mission,
                'soulSummary' => SoulTotals::forMission($mission),
            ]);
        }

        // Generate PDF
        return generatePdf(
            view: 'prf.reports.mission-pdf',
            data: ['mission' => $mission, 'soulSummary' => SoulTotals::forMission($mission)],
            filename: Utils::generateMissionFileName(mission: $mission, type: 'mission', extension: '.pdf'),
        );
    })->name('missions.export');

    Route::get('/missions/{missionUlid}/expenses', function (Request $request, string $missionUlid) {
        $mission = Mission::query()
            ->with([
                'schoolTerm',
                'missionType',
                'school',
                'school.schoolContacts',
                'school.schoolContacts.contactType',
                'missionSubscriptions',
                'missionSubscriptions.member',
                'souls',
                'souls.classGroup',
                'weatherForecasts',
                'missionSessions',
                'missionSessions.facilitator',
                'missionSessions.speaker',
                'missionSessions.classGroup',
                'debriefNotes',
                'missionQuestions',
                // Accounting & Financial data
                'accountingEvent',
                'accountingEvent.allocationEntries',
                'accountingEvent.allocationEntries.expenseCategory',
                'accountingEvent.allocationEntries.member',
                'accountingEvent.requisitions',
                'accountingEvent.requisitions.member',
                'accountingEvent.requisitions.approvedBy',
                'accountingEvent.requisitions.requisitionItems',
                'accountingEvent.requisitions.requisitionItems.expenseCategory',
                'accountingEvent.refunds',
            ])
            ->whereUlid($missionUlid)
            ->firstOrFail();

        // Generate the financial report and save it to a file
        return Excel::download(
            export: new Export(accountingEventId: $mission->accountingEvent->id),
            fileName: Utils::generateMissionFileName(mission: $mission, type: 'financial', extension: '.xlsx'),
        );
    })->name('mission-expenses.export');
});

// Fallback route - exclude broadcasting, livewire, admin and docs (in local)
$excludePattern = app()->environment(['local', 'development'])
    ? '^(?!broadcasting|livewire-|docs).*'
    : '^(?!broadcasting|livewire-).*';

Route::any('{any}', function () {
    return response()->json([
        'message' => 'Resource not found.',
    ], 200);
})->where('any', $excludePattern)->name('fallback');
