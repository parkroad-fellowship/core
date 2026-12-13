<?php

use App\Enums\PRFProcessingStatus;
use App\Models\AccountTransfer;
use App\Models\LedgerEntry;
use App\Models\LedgerImport;
use App\Services\Finance\WorkbookImporter;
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
                if ($value !== null) {
                    $sheet->setCellValue($column . $number, $value);
                }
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
function importCashbook(string $path, array $mapping = [], bool $void = false): array
{
    $import = LedgerImport::create([
        'file_path' => $path,
        'original_name' => 'cashbook.xlsx',
        'year' => 2026,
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
