<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFLedgerFlow;
use App\Enums\PRFProcessingStatus;
use App\Jobs\AccountTransfer\CreateJob as CreateTransferJob;
use App\Jobs\FinancialAccount\SetOpeningBalanceJob;
use App\Models\AccountTransfer;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerImport;
use App\Models\Requisition;
use App\Services\Finance\ChartOfAccounts;
use App\Services\Finance\Ledger;
use App\Services\Finance\WorkbookImporter;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * A small invented cashbook. Rows are [date, counterparty, description, receipts, payments, desk]
 * and start at row 4, as row 3 is read as the opening balance.
 *
 * @param  array<string, list<array<int, mixed>>>  $sheets
 * @param  array<string, mixed>  $unloaded  cells of a sheet the importer never loads
 */
function cashbook(array $sheets, array $unloaded = []): string
{
    $book = new Spreadsheet();
    $book->removeSheetByIndex(0);

    if ($unloaded !== []) {
        $other = $book->createSheet()->setTitle('Other');

        foreach ($unloaded as $cell => $value) {
            $other->setCellValue($cell, $value);
        }
    }

    foreach ($sheets as $title => $rows) {
        $sheet = $book->createSheet()->setTitle($title);
        $sheet->fromArray(
            ['Date', 'Paid to', 'Description', 'Reference', 'Receipts', 'Payments', null, null, 'Desk/Category'],
            null,
            'A2',
        );

        foreach ($rows as $offset => [$date, $counterparty, $description, $receipts, $payments, $desk]) {
            $number = $offset + 4;

            foreach ([
                'A' => $date,
                'B' => $counterparty,
                'C' => $description,
                'E' => $receipts,
                'F' => $payments,
                'I' => $desk,
            ] as $column => $value) {
                if ($value === null) {
                    continue;
                }

                // Explicit type: an earlier export in the same process leaves a text-only value binder behind.
                is_string($value) && str_starts_with($value, '=')
                    ? $sheet->setCellValueExplicit($column . $number, $value, DataType::TYPE_FORMULA)
                    : $sheet->setCellValue($column . $number, $value);
            }
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'cashbook') . '.xlsx';
    new Xlsx($book)->save($path);

    return $path;
}

/**
 * @param  array<string, mixed>  $mapping
 * @return array<string, mixed>
 */
function importCashbook(string $path, array $mapping = [], bool $void = false, int $year = 2026): array
{
    $import = LedgerImport::create([
        'file_path' => $path,
        'original_name' => 'cashbook.xlsx',
        'year' => $year,
        'status' => PRFProcessingStatus::PROCESSING,
        'mapping' => $mapping,
        'void_unaccounted' => $void,
    ]);

    return app(WorkbookImporter::class)->import($import);
}

function transferRow(int $receipts = 0, int $payments = 0): array
{
    return ['05/03/2026', null, 'Move', $receipts ?: null, $payments ?: null, 'Inter a/c transfer'];
}

function giftRow(string $name, int $amount, string $date = '05/03/2026'): array
{
    return [$date, $name, 'Gift', $amount, null, 'Member Contribution'];
}

it('imports two identical same-day transfers as two', function () {
    $path = cashbook([
        'Paybill 2026' => [transferRow(payments: 1_000), transferRow(payments: 1_000)],
        'bank 2026' => [transferRow(receipts: 1_000), transferRow(receipts: 1_000)],
    ]);

    $summary = importCashbook($path);
    $again = importCashbook($path);

    expect($summary['transfers_paired'])
        ->toBe(2)
        ->and($again['posted'])
        ->toBe(0)
        ->and(AccountTransfer::query()->count())
        ->toBe(2)
        ->and(LedgerEntry::query()->count())
        ->toBe(4);
});

it('previews an opening balance as Opening, not Receipts', function () {
    $path = cashbook([
        'Paybill 2026' => [['01/01/2026', 'Opening Balance', null, 2_000, null, null], giftRow('Jane Giver', 100)],
    ]);

    $preview = app(WorkbookImporter::class)->preview($path, 2026);

    expect($preview->sheets[0])->opening->toBe(2_000)->receipts->toBe(100);
});

it('books a move into M-Shwari as a transfer, not income', function () {
    $summary = importCashbook(cashbook([
        'M-pesa 2026' => [transferRow(payments: 5_000)],
        'M-shwari' => [['05/03/2026', null, 'From M-Pesa', 5_000, null, null]],
    ]));

    expect($summary['transfers_paired'])
        ->toBe(1)
        ->and(LedgerEntry::query()->whereNotNull('receipt_number')->count())
        ->toBe(0);
});

it('asks about an M-Shwari movement with no other leg, and can book it as a transfer', function () {
    $path = cashbook(['M-shwari' => [['05/03/2026', null, 'Deposit', 5_000, null, null]]]);

    $preview = app(WorkbookImporter::class)->preview($path, 2026);

    expect($preview->unmapped)->toHaveKey('deposit')->and($preview->mappedRows)->toBe(0);

    importCashbook($path, ['deposit' => 'transfer']);

    expect(LedgerEntry::query()->sole()->ledgerCategory->code)->toBe('transfer');
});

it('reads the cached value of a cell that refers to a sheet not loaded', function () {
    importCashbook(cashbook([
        'bank 2026' => [['05/03/2026', 'Jane Giver', 'Gift', '=Other!A1', null, 'Member Contribution']],
    ], ['A1' => 700]));

    expect(LedgerEntry::query()->sole()->amount)->toBe(700);
});

it('lists a row it could not read instead of dropping it', function () {
    $preview = app(WorkbookImporter::class)->preview(cashbook([
        'bank 2026' => [['05/03/2026', 'Jane Giver', 'Gift', 'seven hundred', null, null]],
    ]), 2026);

    expect($preview->skippedSamples)->toBe([
        ['sheet' => 'bank 2026', 'row' => 4, 'reason' => 'Could not read the amount'],
    ]);
});

it('lets a blank-label row be mapped', function () {
    importCashbook(cashbook(['bank 2026' => [['05/03/2026', null, null, 300, null, null]]]), [
        '(blank)' => 'income.other',
    ]);

    expect(LedgerEntry::query()->sole()->ledgerCategory->code)->toBe('income.other');
});

it('lists a date outside the import year instead of guessing', function () {
    $summary = importCashbook(cashbook([
        'bank 2026' => [
            giftRow('Jane Giver', 100),
            giftRow('John Giver', 200, '05/03/2025'),
            [null, 'Mary Giver', 'Gift', 300, null, 'Member Contribution'],
        ],
    ]));

    expect($summary['posted'])
        ->toBe(1)
        ->and(array_column($summary['skipped_rows'], 'reason'))
        ->toBe(['Date 2025-03-05 is outside 2026', 'No date']);
});

it('replaces the old line when a corrected row is re-imported', function () {
    importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 100)]]));
    $old = LedgerEntry::query()->sole();

    $summary = importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 150)]]));
    $new = LedgerEntry::query()->sole();

    expect($summary['replaced'])
        ->toBe(1)
        ->and($new->amount)
        ->toBe(150)
        ->and($new->receipt_number)
        ->not
        ->toBe($old->receipt_number)
        ->and(LedgerEntry::onlyTrashed()->sole()->receipt_number)
        ->toBe($old->receipt_number);
});

it('keeps lines as they are when a row is inserted above them', function () {
    importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 100)]]));
    $jane = LedgerEntry::query()->sole();

    $summary = importCashbook(cashbook(['bank 2026' => [giftRow('John Giver', 100), giftRow('Jane Giver', 100)]]));

    expect([$summary['posted'], $summary['replaced']])
        ->toBe([1, 0])
        ->and($jane->fresh()->counterparty)
        ->toBe('Jane Giver')
        ->and(LedgerEntry::query()->count())
        ->toBe(2);
});

it('recognises a moved line posted before wording was escaped', function () {
    $row = ['05/03/2026', 'Jane Giver', 'Gift | March', 100, null, 'Member Contribution'];
    importCashbook(cashbook(['bank 2026' => [$row]]));
    $jane = LedgerEntry::query()->sole();
    [$date, $flow, $amount] = explode('|', (string) $jane->import_fingerprint);
    $jane->updateQuietly([
        'import_fingerprint' => implode('|', [$date, $flow, $amount, sha1('jane giver|gift | march|')]),
    ]);

    $summary = importCashbook(cashbook(['bank 2026' => [giftRow('John Giver', 200), $row]]));

    expect([$summary['posted'], $summary['replaced']])->toBe([1, 0])->and(LedgerEntry::query()->count())->toBe(2);
});

it('reposts both sides of a transfer when its rows are corrected', function () {
    $book = fn(int $amount): string => cashbook([
        'Paybill 2026' => [transferRow(payments: $amount)],
        'bank 2026' => [transferRow(receipts: $amount)],
    ]);
    importCashbook($book(1_000));

    importCashbook($book(1_200));

    expect(AccountTransfer::query()->sole()->amount)
        ->toBe(1_200)
        ->and(LedgerEntry::query()->pluck('amount')->all())
        ->toBe([1_200, 1_200]);
});

it('takes over a transfer an earlier import posted before rows were remembered', function () {
    $chart = app(ChartOfAccounts::class);
    $earlier = LedgerImport::create([
        'file_path' => 'old.xlsx',
        'original_name' => 'old.xlsx',
        'year' => 2026,
        'status' => PRFProcessingStatus::COMPLETED,
    ]);
    CreateTransferJob::dispatchSync([
        'from_financial_account_ulid' => $chart->account(PRFFinancialAccountType::PAYBILL)->ulid,
        'to_financial_account_ulid' => $chart->account(PRFFinancialAccountType::BANK)->ulid,
        'amount' => 1_000,
        'transferred_on' => '2026-03-05',
    ])
        ->ledgerEntries()
        ->get()
        ->each(fn(LedgerEntry $line) => $line->updateQuietly(['ledger_import_id' => $earlier->id]));
    $book = fn(int $amount): string => cashbook([
        'Paybill 2026' => [transferRow(payments: $amount)],
        'bank 2026' => [transferRow(receipts: $amount)],
    ]);

    importCashbook($book(1_000));
    importCashbook($book(1_200));

    expect(AccountTransfer::query()->sole()->amount)->toBe(1_200);
});

it('stores which rows were left unmapped', function () {
    $summary = importCashbook(cashbook([
        'bank 2026' => [['05/03/2026', 'Vendor', 'Chairs', null, 900, 'Furniture']],
    ]));

    expect($summary['unmapped_rows'])
        ->toHaveCount(1)
        ->and($summary['unmapped_rows'][0])
        ->toMatchArray(['sheet' => 'bank 2026', 'row' => 4, 'amount' => 900, 'label' => 'Furniture']);
});

it('lists the line of a deleted row and voids it only when asked', function () {
    $both = [giftRow('Jane Giver', 100), giftRow('John Giver', 200)];
    importCashbook(cashbook(['bank 2026' => $both]));
    $fewer = cashbook(['bank 2026' => [giftRow('Jane Giver', 100)]]);

    $preview = app(WorkbookImporter::class)->preview($fewer, 2026);
    $kept = importCashbook($fewer);

    expect(array_column($preview->unaccountedLines, 'amount'))
        ->toBe([200])
        ->and($preview->unaccountedLines[0]['receipt_sent'])
        ->toBeFalse()
        ->and($kept['voided'])
        ->toBe(0)
        ->and(LedgerEntry::query()->count())
        ->toBe(2);

    $voided = importCashbook($fewer, void: true);

    expect($voided['voided'])->toBe(1)->and(LedgerEntry::query()->sole()->amount)->toBe(100);
});

it('reports the old line of a row that was moved and edited', function () {
    importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 100)]]));

    $summary = importCashbook(cashbook(['bank 2026' => [giftRow('John Giver', 500), giftRow('Jane Giver', 150)]]));

    expect($summary['posted'])->toBe(2)->and(array_column($summary['unaccounted'], 'amount'))->toBe([100]);
});

it('applies a changed category, voiding the receipt when income becomes a refund', function () {
    $path = cashbook(['bank 2026' => [['05/03/2026', 'Jane Giver', 'Gift', 500, null, 'Harambee']]]);
    importCashbook($path, ['harambee' => 'income.other']);
    $number = LedgerEntry::query()->sole()->receipt_number;

    importCashbook($path, ['harambee' => 'income.gik']);
    $line = LedgerEntry::query()->sole();

    expect($line->ledgerCategory->code)->toBe('income.gik')->and($line->receipt_number)->toBe($number);

    importCashbook($path, ['harambee' => 'expense.desk.5']);
    $refund = LedgerEntry::query()->sole();

    expect($refund->ledgerCategory->code)
        ->toBe('refund.desk.5')
        ->and($refund->receipt_number)
        ->toBeNull()
        ->and(LedgerEntry::onlyTrashed()->sole()->receipt_number)
        ->toBe($number);
});

it('does not give a new payer the details of the old one', function () {
    importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 100)]]));
    LedgerEntry::query()->sole()->updateQuietly(['giver_email' => 'jane@example.com']);

    importCashbook(cashbook(['bank 2026' => [giftRow('John Giver', 100)]]));
    $line = LedgerEntry::query()->sole();

    expect($line->counterparty)->toBe('John Giver')->and($line->giver_email)->toBeNull();
});

/**
 * A line as imports posted it before rows were remembered.
 */
function legacyLine(FinancialAccount $account, int $year, int $amount): LedgerEntry
{
    $import = LedgerImport::create([
        'file_path' => 'old.xlsx',
        'original_name' => 'old.xlsx',
        'year' => $year,
        'status' => PRFProcessingStatus::COMPLETED,
    ]);

    return app(Ledger::class)->post([
        'financial_account_id' => $account->id,
        'ledger_category_id' => app(ChartOfAccounts::class)->category('income.other')->id,
        'flow' => PRFLedgerFlow::RECEIPT,
        'amount' => $amount,
        'transacted_on' => '2026-01-20',
        'ledger_import_id' => $import->id,
        'source_key' => "import:legacy-{$year}-{$amount}",
    ]);
}

it('never voids a line on a sheet with a row it could not book', function () {
    importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 100), giftRow('John Giver', 200)]]));
    $doubtful = cashbook([
        'bank 2026' => [
            giftRow('Jane Giver', 100),
            // John's row is gone; the rows that can't be booked are elsewhere.
            [null, null, null, null, null, null],
            ['05/03/2026', 'Vendor', 'Chairs', null, 900, 'Furniture'],
            ['05/03/2026', 'Mary Giver', 'Gift', 'seven hundred', null, null],
        ],
    ]);

    $preview = app(WorkbookImporter::class)->preview($doubtful, 2026);
    $summary = importCashbook($doubtful, void: true);

    expect(array_column($preview->unaccountedLines, 'voidable'))
        ->toBe([false])
        ->and($summary['voided'])
        ->toBe(0)
        ->and(LedgerEntry::query()->count())
        ->toBe(2);
});

it('never voids an older line of an account two sheets share', function () {
    config()->set('prf.finance.import.sheets', [
        'bank {year}' => PRFFinancialAccountType::BANK,
        'bank two {year}' => PRFFinancialAccountType::BANK,
    ]);
    $path = cashbook([
        'bank 2026' => [giftRow('Jane Giver', 100)],
        'bank two 2026' => [giftRow('John Giver', 200)],
    ]);
    importCashbook($path);
    legacyLine(FinancialAccount::query()->where('type', PRFFinancialAccountType::BANK)->sole(), 2026, 700);

    $summary = importCashbook($path, void: true);

    expect(array_column($summary['unaccounted'], 'voidable'))->toBe([false])->and($summary['voided'])->toBe(0);
});

it('voids an older line of this year but leaves one from another year\'s workbook', function () {
    $path = cashbook(['bank 2026' => [giftRow('Jane Giver', 100)]]);
    importCashbook($path);
    $account = FinancialAccount::query()->where('type', PRFFinancialAccountType::BANK)->sole();
    $mine = legacyLine($account, 2026, 700);
    $other = legacyLine($account, 2025, 800);

    $summary = importCashbook($path, void: true);

    expect($summary['voided'])
        ->toBe(1)
        ->and($mine->fresh()->trashed())
        ->toBeTrue()
        ->and($other->fresh()->trashed())
        ->toBeFalse();
});

it('keeps a charge added by hand when both sides of its transfer are voided', function () {
    importCashbook(cashbook([
        'Paybill 2026' => [transferRow(payments: 1_000), giftRow('Jane Giver', 100)],
        'bank 2026' => [transferRow(receipts: 1_000), giftRow('John Giver', 200)],
    ]));
    $transfer = AccountTransfer::query()->sole();
    app(Ledger::class)->post([
        'financial_account_id' => $transfer->from_financial_account_id,
        'ledger_category_id' => app(ChartOfAccounts::class)->transactionCosts()->id,
        'flow' => PRFLedgerFlow::PAYMENT,
        'amount' => 33,
        'transacted_on' => '2026-03-05',
        'account_transfer_id' => $transfer->id,
    ]);
    // The transfer rows are gone; the gifts keep their rows' place.
    $without = cashbook([
        'Paybill 2026' => [[null, null, null, null, null, null], giftRow('Jane Giver', 100)],
        'bank 2026' => [[null, null, null, null, null, null], giftRow('John Giver', 200)],
    ]);

    $summary = importCashbook($without, void: true);

    expect($summary['voided'])
        ->toBe(2)
        ->and(AccountTransfer::query()->count())
        ->toBe(0)
        ->and(LedgerEntry::query()->where('amount', 33)->count())
        ->toBe(1)
        ->and(LedgerEntry::query()->where('amount', 1_000)->count())
        ->toBe(0);

    $again = importCashbook($without, void: true);

    expect($again['voided'])->toBe(0)->and(LedgerEntry::query()->where('amount', 33)->count())->toBe(1);
});

it('voids nothing on a sheet where a dated row was read as a TOTAL row', function () {
    importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 100), giftRow('John Giver', 200)]]));
    $doubtful = cashbook([
        'bank 2026' => [
            giftRow('Jane Giver', 100),
            ['05/03/2026', 'Totally Fresh Ltd', 'Fruit', null, 900, 'Transport'],
        ],
    ]);

    $preview = app(WorkbookImporter::class)->preview($doubtful, 2026);
    $summary = importCashbook($doubtful, void: true);

    expect(array_column($preview->unaccountedLines, 'voidable'))->toBe([false])->and($summary['voided'])->toBe(0);
});

it('does not read an underscore in a sheet name as a wildcard', function () {
    config(['prf.finance.import.sheets' => [
        'bank_{year}' => PRFFinancialAccountType::BANK,
        'bankx{year}' => PRFFinancialAccountType::BANK,
    ]]);
    importCashbook(cashbook([
        'bank_2026' => [giftRow('Jane Giver', 100)],
        'bankx2026' => [giftRow('John Giver', 200)],
    ]));

    $preview = app(WorkbookImporter::class)->preview(cashbook(['bank_2026' => [giftRow('Jane Giver', 100)]]), 2026);

    expect($preview->unaccountedLines)->toBeEmpty();
});

it('still voids on a sheet with an undated totals row', function () {
    importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 100), giftRow('John Giver', 200)]]));
    $totalled = cashbook([
        'bank 2026' => [
            giftRow('Jane Giver', 100),
            [null, 'TOTAL', null, 100, null, null],
        ],
    ]);

    $preview = app(WorkbookImporter::class)->preview($totalled, 2026);
    $summary = importCashbook($totalled, void: true);

    expect(array_column($preview->unaccountedLines, 'voidable'))->toBe([true])->and($summary['voided'])->toBe(1);
});

/**
 * A year's bank sheet: its opening balance and one gift of 100.
 */
function yearBook(int $year, ?int $opening): string
{
    $gift = giftRow('Jane Giver', 100, "05/03/{$year}");

    return cashbook([
        "bank {$year}" => $opening === null
            ? [$gift]
            : [["01/01/{$year}", 'Opening Balance', null, $opening, null, null], $gift],
    ]);
}

function bankAccount(): FinancialAccount
{
    return FinancialAccount::query()->where('type', PRFFinancialAccountType::BANK)->sole();
}

function openingAmounts(): array
{
    return LedgerEntry::query()
        ->where('ledger_category_id', app(ChartOfAccounts::class)->openingBalance()->id)
        ->orderBy('transacted_on')
        ->pluck('amount')
        ->all();
}

function setOpeningByHand(int $amount, string $date): void
{
    SetOpeningBalanceJob::dispatchSync([
        'financial_account_ulid' => bankAccount()->ulid,
        'amount' => $amount,
        'transacted_on' => $date,
    ]);
}

it('books a later year\'s opening balance only once', function () {
    importCashbook(yearBook(2025, 1_000), year: 2025);

    $summary = importCashbook(yearBook(2026, 1_100));

    expect(openingAmounts())
        ->toBe([1_000])
        ->and($summary['opening_notes'])
        ->toBe([])
        ->and((int) bankAccount()->balance)
        ->toBe(1_200);
});

it('reports a later opening that disagrees with the books, without balancing it', function () {
    importCashbook(yearBook(2025, 51_700), year: 2025);
    $path = yearBook(2026, 52_300);

    $preview = app(WorkbookImporter::class)->preview($path, 2026);
    $before = LedgerEntry::query()->count();
    $summary = importCashbook($path);

    expect($before)
        ->toBe(2)
        ->and($preview->openingNotes[0])
        ->toContain('Workbook opens at 52,300; the books close at 51,800; 500 unexplained')
        ->and($preview->openingBalances[0]['posted'])
        ->toBeFalse()
        ->and($summary['opening_notes'])
        ->toBe($preview->openingNotes)
        ->and($summary['posted'])
        ->toBe(1)
        ->and(openingAmounts())
        ->toBe([51_700]);
});

it('replaces a newer year\'s imported opening when an older year is imported', function () {
    importCashbook(yearBook(2026, 1_100));
    $older = yearBook(2025, 1_000);

    $preview = app(WorkbookImporter::class)->preview($older, 2025);
    $untouched = openingAmounts();
    $summary = importCashbook($older, year: 2025);
    importCashbook(yearBook(2026, 1_100));

    expect($untouched)
        ->toBe([1_100])
        ->and($preview->openingNotes[0])
        ->toContain('is removed')
        ->and($summary['opening_notes'])
        ->toBe($preview->openingNotes)
        ->and(openingAmounts())
        ->toBe([1_000])
        ->and((int) bankAccount()->balance)
        ->toBe(1_200);
});

it('removes a newer imported opening even when the older year has none, and says what differs', function () {
    importCashbook(yearBook(2026, 1_100));
    $older = yearBook(2025, null);

    $preview = app(WorkbookImporter::class)->preview($older, 2025);
    $summary = importCashbook($older, year: 2025);

    expect(openingAmounts())
        ->toBe([])
        ->and($summary['opening_notes'])
        ->toBe($preview->openingNotes)
        ->and($summary['opening_notes'][1])
        ->toContain('The removed 2026 opening was 1,100; the books close 2025 at 100; 1,000 unexplained');
});

it('removes an already doubled opening when its year is imported again', function () {
    importCashbook(yearBook(2026, 1_100));
    legacyLine(bankAccount(), 2025, 1_100)->update(['transacted_on' => '2025-06-01']);

    $summary = importCashbook(yearBook(2026, 1_100), void: true);

    expect(openingAmounts())
        ->toBe([])
        ->and($summary['opening_notes'][0])
        ->toContain('is removed')
        ->and($summary['voided'])
        ->toBe(0)
        ->and((int) bankAccount()->balance)
        ->toBe(1_200);
});

it('removes a later imported opening when one is set by hand before it', function () {
    importCashbook(yearBook(2026, 1_100));
    setOpeningByHand(700, '2025-01-01');
    importCashbook(yearBook(2026, 1_100));

    expect(openingAmounts())->toBe([700]);
});

it('refuses an older year while a newer opening set by hand stands', function () {
    importCashbook(yearBook(2026, null));
    setOpeningByHand(700, '2026-01-01');
    $older = yearBook(2025, 1_000);

    $preview = app(WorkbookImporter::class)->preview($older, 2025);

    expect(fn() => importCashbook($older, year: 2025))->toThrow(RuntimeException::class, 'would count the money twice');
    expect($preview->openingNotes[0])
        ->toContain('would count the money twice')
        ->and(openingAmounts())
        ->toBe([700])
        ->and((int) bankAccount()->balance)
        ->toBe(800);
});

it('refuses rows dated before an opening set by hand, mid-year or after earlier entries', function (
    ?int $imported,
    string $setOn,
    int $year,
) {
    // With no history, the seeded bank account is all there is.
    if ($imported !== null) {
        importCashbook(yearBook($imported, null), year: $imported);
    }

    setOpeningByHand(700, $setOn);
    $path = yearBook($year, 1_000);
    $before = LedgerEntry::query()->count();

    $preview = app(WorkbookImporter::class)->preview($path, $year);

    expect(implode(' ', $preview->openingNotes))->toContain('would count the money twice');
    expect(fn() => importCashbook($path, year: $year))->toThrow(RuntimeException::class, 'would count the money twice');
    expect(LedgerEntry::query()->count())->toBe($before)->and(openingAmounts())->toHaveCount(1);
})->with([
    'mid-year, no history' => [null, '2025-06-30', 2025],
    'older year, after earlier entries' => [2026, '2026-04-01', 2025],
]);

it('re-imports an older year under a later opening set by hand against it', function () {
    importCashbook(yearBook(2025, 1_000), year: 2025);
    setOpeningByHand(1_500, '2026-01-01');

    $summary = importCashbook(yearBook(2025, 1_000), year: 2025);

    expect(openingAmounts())
        ->toBe([1_000, 400])
        ->and((int) bankAccount()->balance)
        ->toBe(1_500)
        ->and($summary['opening_notes'][0])
        ->toContain('Set it again');
});

it('removes this year\'s imported opening when one is keyed in by hand for the year', function () {
    importCashbook(yearBook(2026, 1_100));
    app(Ledger::class)->post([
        'financial_account_id' => bankAccount()->id,
        'ledger_category_id' => app(ChartOfAccounts::class)->openingBalance()->id,
        'flow' => PRFLedgerFlow::RECEIPT,
        'amount' => 700,
        'transacted_on' => '2026-01-01',
    ]);

    importCashbook(yearBook(2026, 1_100));

    expect(openingAmounts())
        ->toBe([700])
        ->and((int) bankAccount()->balance)
        ->toBe(800);
});

it('does not post over an opening set by hand for the same year', function () {
    importCashbook(yearBook(2026, 1_100));
    setOpeningByHand(700, '2026-01-01');

    $summary = importCashbook(yearBook(2026, 1_200), void: true);
    importCashbook(yearBook(2026, 1_100));

    expect(openingAmounts())
        ->toBe([700])
        ->and($summary['opening_notes'][0])
        ->toContain('set by hand')
        ->and((int) bankAccount()->balance)
        ->toBe(800);
});

it('sets a later opening by hand as only what the books do not already carry', function () {
    importCashbook(yearBook(2025, 1_000), year: 2025);

    setOpeningByHand(1_500, '2026-01-01');

    expect(openingAmounts())
        ->toBe([1_000, 400])
        ->and((int) bankAccount()->balance)
        ->toBe(1_500);
});

it('keeps an unbookable leg of a transfer whose other leg is corrected', function () {
    importCashbook(cashbook([
        'Paybill 2026' => [transferRow(payments: 1_000)],
        'bank 2026' => [transferRow(receipts: 1_000)],
    ]));

    $summary = importCashbook(cashbook([
        'Paybill 2026' => [['05/03/2026', null, 'Move', null, 1_000, 'Mystery']],
        'bank 2026' => [transferRow(receipts: 1_200)],
    ]));
    $paybill = FinancialAccount::query()->where('type', PRFFinancialAccountType::PAYBILL)->sole();

    expect($summary['unmapped'])
        ->toBe(1)
        ->and(LedgerEntry::query()->where('financial_account_id', $paybill->id)->sole()->amount)
        ->toBe(1_000)
        ->and((int) bankAccount()->balance)
        ->toBe(1_200);
});

it('previews a row whose category is gone as unmapped, as the import books it', function () {
    $preview = app(WorkbookImporter::class)->preview(
        cashbook(['bank 2026' => [['05/03/2026', 'Vendor', 'Chairs', null, 900, 'Furniture']]]),
        2026,
        ['furniture' => 'expense.gone'],
    );

    expect($preview->mappedRows)->toBe(0)->and($preview->sheets[0]['unmapped'])->toBe(1);
});

it('does not mark as paid a requisition approved after the workbook\'s last row', function () {
    importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 100, '05/09/2026')]]));
    $requisition = Requisition::factory()->create([
        'approval_status' => PRFApprovalStatus::APPROVED,
        'approved_at' => '2026-04-01',
        'total_amount' => 6_000,
    ]);

    // The cashbook began before the approval, so the requisition is awaiting payout.
    FinancialAccount::query()->get()->each(
        fn(FinancialAccount $account) => $account->forceFill(['created_at' => '2026-01-01'])->saveQuietly(),
    );
    expect(Requisition::query()->awaitingDisbursement()->pluck('ulid')->all())->toBe([$requisition->ulid]);

    $summary = importCashbook(cashbook(['bank 2026' => [giftRow('John Giver', 100)]]));

    expect($summary['marked_paid'])->toBe([])->and($requisition->fresh()->paid_outside_ledger_at)->toBeNull();
});

it('lists a date that does not exist instead of rolling it over', function () {
    $preview = app(WorkbookImporter::class)->preview(cashbook([
        'bank 2026' => [['2026/04/31', 'Jane Giver', 'Gift', 100, null, 'Member Contribution']],
    ]), 2026);

    expect($preview->skippedSamples)->toBe([
        ['sheet' => 'bank 2026', 'row' => 4, 'reason' => 'Could not read the date'],
    ]);
});

it('tells apart wording that differs only in where a bar falls', function () {
    importCashbook(cashbook(['bank 2026' => [['05/03/2026', 'Jane|Giver', 'Gift', 100, null, 'Member Contribution']]]));

    $summary = importCashbook(cashbook([
        'bank 2026' => [['05/03/2026', 'Jane', 'Giver|Gift', 100, null, 'Member Contribution']],
    ]));

    expect($summary['skipped'])->toBe(0)->and(LedgerEntry::query()->sole()->counterparty)->toBe('Jane');
});

it('amends the first year\'s opening on a re-upload', function () {
    importCashbook(yearBook(2026, 1_000));
    importCashbook(yearBook(2026, 1_000));
    importCashbook(yearBook(2026, 1_500));

    expect(openingAmounts())->toBe([1_500]);
});

it('does not stretch the payout cutoff with a row it cannot book', function () {
    importCashbook(cashbook(['bank 2026' => [giftRow('Jane Giver', 100)]]));
    FinancialAccount::query()->get()->each(
        fn(FinancialAccount $account) => $account->forceFill(['created_at' => '2026-01-01'])->saveQuietly(),
    );
    $requisition = Requisition::factory()->create([
        'approval_status' => PRFApprovalStatus::APPROVED,
        'approved_at' => '2026-04-01',
        'total_amount' => 6_000,
    ]);

    $summary = importCashbook(cashbook([
        'bank 2026' => [
            giftRow('Jane Giver', 100),
            ['05/09/2026', 'Vendor', 'Chairs', null, 900, 'Furniture'],
        ],
    ]));

    expect($summary['marked_paid'])->toBe([])->and($requisition->fresh()->paid_outside_ledger_at)->toBeNull();
});

it('keeps a newer opening when the older workbook has nothing to book in its place', function () {
    importCashbook(yearBook(2026, 1_100));

    $summary = importCashbook(cashbook([
        'bank 2025' => [['05/03/2025', 'Vendor', 'Chairs', null, 900, 'Furniture']],
    ]), year: 2025);

    expect(openingAmounts())->toBe([1_100])->and($summary['opening_notes'][0])->toContain('is kept');
});

it('remembers an opening set by hand that needed no line', function () {
    importCashbook(yearBook(2026, 1_100));
    setOpeningByHand(0, '2026-01-01');

    $summary = importCashbook(yearBook(2026, 1_100));

    expect(openingAmounts())->toBe([])->and($summary['opening_notes'][0])->toContain('set by hand');
});

it('does not take the payout cutoff from an opening balance', function () {
    $requisition = Requisition::factory()->create([
        'approval_status' => PRFApprovalStatus::APPROVED,
        'approved_at' => '2025-12-20',
        'total_amount' => 6_000,
    ]);
    FinancialAccount::query()->get()->each(
        fn(FinancialAccount $account) => $account->forceFill(['created_at' => '2025-01-01'])->saveQuietly(),
    );

    expect(Requisition::query()->awaitingDisbursement()->pluck('ulid')->all())->toBe([$requisition->ulid]);

    $summary = importCashbook(cashbook([
        'bank 2026' => [['01/01/2026', 'Opening Balance', null, 2_000, null, null]],
    ]));

    expect($summary['marked_paid'])->toBe([])->and($requisition->fresh()->paid_outside_ledger_at)->toBeNull();
});
