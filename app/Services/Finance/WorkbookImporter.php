<?php

namespace App\Services\Finance;

use App\Enums\PRFDeliveryStatus;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFLedgerCategoryKind;
use App\Enums\PRFLedgerChannel;
use App\Enums\PRFLedgerFlow;
use App\Jobs\AccountTransfer\CreateJob as CreateTransferJob;
use App\Jobs\FinancialAccount\CreateJob as CreateAccountJob;
use App\Jobs\LedgerCategory\CreateJob as CreateCategoryJob;
use App\Models\AccountTransfer;
use App\Models\FinancialAccount;
use App\Models\LedgerCategory;
use App\Models\LedgerEntry;
use App\Models\LedgerImport;
use App\Models\Requisition;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Throwable;

/**
 * Reads the treasurer's cashbook workbook (one sheet per account) into ledger lines.
 *
 * The `Handover` sheet is never loaded. Columns are detected by header text and amounts use
 * calculated values (the cached value when a formula points at another sheet). Every posted line
 * remembers its sheet, row and content, so re-importing the same workbook only adds new rows and
 * a corrected row replaces the line it was first booked as. Imported income gets receipt numbers
 * but never sends receipts. An account's opening balance is booked once, by its earliest year.
 *
 * @phpstan-type ParsedRow array{sheet: string, row: int, date: Carbon, counterparty: string|null, description: string|null, reference: string|null, amount: int, flow: PRFLedgerFlow, label: string|null, normalised: string, kind: string, category_code: string|null, date_inherited: bool, occurrence: int, slot: string, needs_choice?: bool, index: int}
 */
class WorkbookImporter
{
    private const TRANSFER_LABELS = ['inter a/c transfer', 'inter account transfer', 'inter-account transfer'];

    /**
     * @var array<string, string>
     */
    private array $categoryNames = [];

    public function __construct(
        private readonly ChartOfAccounts $chart,
        private readonly Ledger $ledger,
    ) {}

    /**
     * Workbook label → category code: lowercase, trimmed, single spaces, quotes unified.
     */
    public static function normaliseLabel(?string $label): string
    {
        $label = str_replace(['’', '‘', '`', 'ʼ'], "'", (string) $label);
        $label = mb_strtolower(trim($label));

        return (string) preg_replace('/\s+/', ' ', $label);
    }

    public function preview(string $path, int $year, array $mapping = []): WorkbookPreview
    {
        $parsed = $this->parse($path, $year, $mapping);
        // Rows the import would demote for want of a category are shown as it would book them.
        $books = $this->previewBooks($year, $parsed, $mapping);
        $pairs = $this->pairTransfers($parsed['rows']);

        $preview = new WorkbookPreview();
        $accountNames = $this->defaultAccountNames();

        $openings = $books['openings'];
        $preview->openingNotes = $books['notes'];

        foreach ($parsed['sheets'] as $sheetName => $sheet) {
            /** @var PRFFinancialAccountType $type */
            $type = $sheet['type'];
            $account = FinancialAccount::query()->active()->where('type', $type)->orderBy('id')->first();
            $rows = array_values(array_filter($parsed['rows'], fn(array $row): bool => $row['sheet'] === $sheetName));

            $receipts = 0;
            $payments = 0;
            $opening = 0;
            $mapped = 0;
            $unmapped = 0;
            $samples = [];

            foreach ($rows as $row) {
                if ($row['kind'] === 'opening') {
                    $opening += $row['amount'] * $row['flow']->sign();
                } elseif ($row['flow'] === PRFLedgerFlow::RECEIPT) {
                    $receipts += $row['amount'];
                } else {
                    $payments += $row['amount'];
                }

                if ($row['kind'] === 'unmapped') {
                    $unmapped++;
                } else {
                    $mapped++;
                }

                if (count($samples) < 5) {
                    $samples[] = [
                        'date' => $row['date']->toDateString(),
                        'counterparty' => $row['counterparty'],
                        'description' => $row['description'],
                        'amount' => $row['amount'],
                        'flow' => $row['flow']->getLabel(),
                        'category' => $this->categoryLabel($row),
                        'date_inherited' => $row['date_inherited'],
                    ];
                }

                if ($row['kind'] !== 'unmapped' && $row['category_code'] !== null) {
                    $label = $this->categoryLabel($row);
                    $preview->mappedCounts[$label] = ($preview->mappedCounts[$label] ?? 0) + 1;
                }

                if ($row['date_inherited']) {
                    $preview->inheritedDateRows++;
                }

                if ($row['kind'] === 'opening') {
                    $preview->openingBalances[] = [
                        'sheet' => $sheetName,
                        'date' => $row['date']->toDateString(),
                        'amount' => $row['amount'],
                        'flow' => $row['flow']->getLabel(),
                        'posted' => !isset($openings['held'][$row['index']]),
                    ];
                }
            }

            if ($account === null) {
                $preview->accountsToCreate[] = [
                    'type' => $type->getLabel(),
                    'name' => $accountNames[$type->value] ?? $sheetName,
                ];
            }

            $preview->sheets[] = [
                'sheet' => $sheetName,
                'account_type' => $type->getLabel(),
                'account_name' => $account?->name,
                'account_exists' => $account !== null,
                'rows' => count($rows),
                'mapped' => $mapped,
                'unmapped' => $unmapped,
                'receipts' => $receipts,
                'payments' => $payments,
                'opening' => $opening,
                'samples' => $samples,
            ];

            $preview->totalRows += count($rows);
            $preview->mappedRows += $mapped;
        }

        foreach ($parsed['unmapped'] as $key => $entry) {
            $preview->unmapped[$key] = $entry;
        }

        $preview->pairedTransfers = $pairs['paired'];
        $preview->unpairedTransfers = $pairs['unpaired'];
        // Every row that could not be read is listed; TOTAL rows are only sampled.
        $isTotal = fn(array $skipped): bool => $skipped['reason'] === 'TOTAL row';
        $preview->skippedRows = count($parsed['skipped']);
        $preview->skippedSamples = [
            ...array_values(array_filter($parsed['skipped'], fn(array $skipped): bool => !$isTotal($skipped))),
            ...array_slice(array_values(array_filter($parsed['skipped'], $isTotal)), 0, 10),
        ];

        $preview->unaccountedLines = $books['unaccounted'];

        return $preview;
    }

    /**
     * Post every mapped row of the import, all or nothing. A row already on the books (even from an
     * earlier import of the same workbook) is skipped; a row corrected since then replaces its line.
     *
     * @return array{opening_notes: list<string>, sheets: array<string, array{rows: int, posted: int, skipped: int, receipts: int, payments: int}>, posted: int, skipped: int, replaced: int, unmapped: int, unaccounted: list<array<string, mixed>>, voided: int, unmapped_rows: list<array<string, mixed>>, skipped_rows: list<array{sheet: string, row: int, reason: string}>, transfers_paired: int, transfers_unpaired: int, accounts_created: list<string>, categories_created: list<string>, marked_paid: list<string>}
     */
    public function import(LedgerImport $import): array
    {
        return DB::transaction(function () use ($import): array {
            // Two imports run one after the other, so the second matches what the first posted. A
            // no-key lock still lets other lines be posted to the accounts meanwhile.
            FinancialAccount::query()->orderBy('id')->lock('for no key update')->get();

            return $this->post($import);
        });
    }

    /**
     * What the import would do to the books (openings, unaccounted lines), worked out without writing
     * anything. Rows whose category is missing are demoted in `$parsed`, as the import does.
     *
     * @param  array{rows: list<array<string, mixed>>, sheets: array<string, array{type: PRFFinancialAccountType}>, skipped: list<array{sheet: string, row: int, reason: string, dated?: bool}>, unmapped: array<string, array{label: string, count: int, sheets: list<string>, example: string|null}>}  $parsed
     * @param  array<string, string|array<string, mixed>>  $mapping
     * @return array{openings: array{held: array<int, true>, superseded: list<LedgerEntry>, notes: list<string>, blocked: list<string>}, notes: list<string>, unaccounted: list<array<string, mixed>>}
     */
    private function previewBooks(int $year, array &$parsed, array $mapping): array
    {
        $accounts = $this->existingAccounts($parsed['sheets']);

        // Rows the import would leave out for want of a category count as unmapped here too. A new
        // category the treasurer described is only created by the import, so it stands in as 0.
        $codeToCategoryId = [];
        foreach ($parsed['rows'] as $row) {
            $code = $row['category_code'];

            if (!is_string($code)) {
                continue;
            }

            if (str_starts_with($code, 'new:')) {
                if (is_array($mapping[substr($code, strlen('new:'))] ?? null)) {
                    $codeToCategoryId[$code] = 0;
                }

                continue;
            }

            $category = $this->findCategory($code);

            if ($category instanceof LedgerCategory) {
                $codeToCategoryId[$code] = $category->id;
            }
        }

        $this->demoteRowsWithMissingCategories($parsed, $codeToCategoryId);

        $rows = $parsed['rows'];
        $pairs = $this->pairTransfers($rows);

        ['posted' => $posted, 'corrected' => $corrected] = $this->matchPostedLines($year, $rows);
        $claims = $this->claimExistingTransfers($accounts, $pairs['paired'], $posted + $corrected);

        $openings = $this->planOpenings($year, $rows, $accounts);
        $openings = $this->blockRowsBeforeHandSetOpenings(
            $openings,
            $year,
            $rows,
            $accounts,
            $posted,
            $corrected,
            $pairs['paired'],
            $claims,
        );
        $unaccounted = $this->unaccountedLines(
            $year,
            $parsed,
            $accounts,
            [...array_values($posted + $corrected), ...$openings['superseded']],
            $claims,
        );

        $adds = $this->addedRows($rows, $openings, $posted, $pairs['paired'], $claims);

        $replaced = [...array_values(array_diff_key($corrected, $openings['held'])), ...$openings['superseded']];

        $closing = function (FinancialAccount $account, int $before) use ($adds, $accounts, $replaced): int {
            $balance = $this->closingBefore($account, $before);

            foreach ($adds as $row) {
                if ($row['kind'] !== 'unmapped' && ($accounts[$row['sheet']] ?? null)?->id === $account->id) {
                    $balance += $row['amount'] * $row['flow']->sign();
                }
            }

            foreach ($replaced as $line) {
                if ((int) $line->financial_account_id === $account->id && $line->transacted_on->year < $before) {
                    $balance -= $line->signed_amount;
                }
            }

            return $balance;
        };

        return [
            'openings' => $openings,
            'notes' => [...$openings['notes'], ...$this->removedOpeningNotes($year, $openings['superseded'], $closing)],
            'unaccounted' => array_map(fn(array $entry): array => $entry['listing'], $unaccounted),
        ];
    }

    /**
     * @return array{opening_notes: list<string>, sheets: array<string, array{rows: int, posted: int, skipped: int, receipts: int, payments: int}>, posted: int, skipped: int, replaced: int, unmapped: int, unaccounted: list<array<string, mixed>>, voided: int, unmapped_rows: list<array<string, mixed>>, skipped_rows: list<array{sheet: string, row: int, reason: string}>, transfers_paired: int, transfers_unpaired: int, accounts_created: list<string>, categories_created: list<string>, marked_paid: list<string>}
     */
    private function post(LedgerImport $import): array
    {
        $mapping = $import->mapping ?? [];
        $parsed = $this->withWorkbook($import, fn(string $path): array => $this->parse($path, $import->year, $mapping));

        $accounts = [];
        $accountsCreated = [];
        foreach ($parsed['sheets'] as $sheetName => $sheet) {
            $accounts[$sheetName] = $this->ensureAccount($sheet['type'], $sheetName, $accountsCreated);
        }

        [$codeToCategoryId, $categoriesCreated] = $this->resolveCategories($parsed['rows'], $mapping);

        $this->demoteRowsWithMissingCategories($parsed, $codeToCategoryId);

        $rows = $parsed['rows'];
        $pairs = $this->pairTransfers($rows);
        $pairedRows = [];
        foreach ($pairs['paired'] as $pair) {
            $pairedRows[$pair['out']['index']] = true;
            $pairedRows[$pair['in']['index']] = true;
        }

        ['posted' => $posted, 'corrected' => $corrected] = $this->matchPostedLines($import->year, $rows);
        $claims = $this->claimExistingTransfers($accounts, $pairs['paired'], $posted + $corrected);
        $openings = $this->planOpenings($import->year, $rows, $accounts);
        $openings = $this->blockRowsBeforeHandSetOpenings(
            $openings,
            $import->year,
            $rows,
            $accounts,
            $posted,
            $corrected,
            $pairs['paired'],
            $claims,
        );

        if ($openings['blocked'] !== []) {
            throw new RuntimeException(implode(' ', $openings['blocked']));
        }

        // Lines being removed here are neither unaccounted for nor there to be voided or matched.
        $unaccounted = $this->unaccountedLines(
            $import->year,
            $parsed,
            $accounts,
            [...array_values($posted + $corrected), ...$openings['superseded']],
            $claims,
        );
        $posted = $this->withoutSuperseded($posted, $openings['superseded']);
        // A held opening row posts nothing, so a line already standing for it is not amended.
        $corrected = array_diff_key($corrected, $openings['held']);

        foreach ($openings['superseded'] as $line) {
            $this->retireLine($line);
        }

        $void = [];
        if ($import->void_unaccounted) {
            foreach ($unaccounted as $entry) {
                if ($entry['listing']['voidable']) {
                    $void[$entry['line']->id] = $entry['line'];
                }
            }
        }

        $transferCategoryId = $this->chart->transfer()->id;

        foreach ($posted as $index => $line) {
            $row = $rows[$index];

            // Remember where the row is now.
            $line->updateQuietly([
                'import_row_key' => $this->rowReference($import->year, $row),
                'import_fingerprint' => $this->fingerprint($row),
            ]);

            // Same words and money, booked differently this time: that has to take effect too.
            $categoryId = $row['kind'] === 'transfer'
                ? $transferCategoryId
                : $codeToCategoryId[(string) $row['category_code']] ?? null;

            if (
                $row['kind'] !== 'unmapped'
                && $categoryId !== null
                && !$line->trashed()
                && (int) $line->ledger_category_id !== (int) $categoryId
            ) {
                $corrected[$index] = $line;
                unset($posted[$index]);
            }
        }

        $carried = [];
        $amended = [];
        $retiredTransfers = [];

        foreach ($corrected as $index => $line) {
            $row = $rows[$index];

            if ($line->account_transfer_id !== null) {
                if (!isset($retiredTransfers[$line->account_transfer_id])) {
                    $retiredTransfers[$line->account_transfer_id] = true;
                    $this->retireTransfer((int) $line->account_transfer_id, $rows, $posted, $corrected, $void);
                }

                continue;
            }

            $categoryId = $codeToCategoryId[(string) $row['category_code']] ?? null;

            if ($this->canAmend($line, $row, $accounts[$row['sheet']], $categoryId)) {
                $line->update([
                    'ledger_category_id' => $categoryId,
                    'description' => $row['description'],
                    'reference' => $row['reference'],
                    'ledger_import_id' => $import->id,
                    'import_row_key' => $this->rowReference($import->year, $row),
                    'import_fingerprint' => $this->fingerprint($row),
                ]);
                $amended[$index] = true;

                continue;
            }

            // What was added to the line in the app belongs to the person it names.
            if (self::normaliseLabel($line->counterparty) === self::normaliseLabel($row['counterparty'])) {
                $carried[$index] = $line->only(['member_id', 'giver_email', 'giver_phone', 'accounting_event_id']);
            }

            $this->retireLine($line);
        }

        foreach ($void as $line) {
            if ($line->account_transfer_id === null) {
                $this->retireLine($line);
            } elseif (!isset($retiredTransfers[$line->account_transfer_id])) {
                $retiredTransfers[$line->account_transfer_id] = true;
                $this->retireTransfer((int) $line->account_transfer_id, $rows, $posted, $corrected, $void);
            }
        }

        $summary = [
            'sheets' => [],
            'posted' => 0,
            'skipped' => 0,
            'replaced' => count($corrected),
            'unmapped' => 0,
            'unaccounted' => array_map(fn(array $entry): array => [
                ...$entry['listing'],
                'voided' => isset($void[$entry['line']->id]),
            ], $unaccounted),
            'voided' => count($void),
            'unmapped_rows' => [],
            'skipped_rows' => array_values(array_filter(
                $parsed['skipped'],
                fn(array $skipped): bool => $skipped['reason'] !== 'TOTAL row',
            )),
            'transfers_paired' => 0,
            'transfers_unpaired' => 0,
            'accounts_created' => $accountsCreated,
            'categories_created' => $categoriesCreated,
        ];

        foreach ($rows as $index => $row) {
            $sheet = $row['sheet'];
            $summary['sheets'][$sheet] ??= [
                'rows' => 0,
                'posted' => 0,
                'skipped' => 0,
                'receipts' => 0,
                'payments' => 0,
            ];
            $summary['sheets'][$sheet]['rows']++;

            if ($row['flow'] === PRFLedgerFlow::RECEIPT) {
                $summary['sheets'][$sheet]['receipts'] += $row['amount'];
            } else {
                $summary['sheets'][$sheet]['payments'] += $row['amount'];
            }

            if (isset($amended[$index])) {
                continue;
            }

            if (isset($posted[$index])) {
                $summary['sheets'][$sheet]['skipped']++;
                $summary['skipped']++;

                continue;
            }

            if (isset($openings['held'][$index])) {
                continue;
            }

            $categoryId = $codeToCategoryId[(string) $row['category_code']] ?? null;

            if ($row['kind'] === 'unmapped' || $row['kind'] !== 'transfer' && $categoryId === null) {
                $summary['unmapped']++;
                $summary['unmapped_rows'][] = [
                    'sheet' => $sheet,
                    'row' => $row['row'],
                    'date' => $row['date']->toDateString(),
                    'amount' => $row['amount'],
                    'flow' => $row['flow']->getLabel(),
                    'label' => $row['label'] ?? $row['description'] ?? $row['counterparty'] ?? '(blank)',
                ];

                continue;
            }

            if ($row['kind'] === 'transfer') {
                if (isset($pairedRows[$index])) {
                    continue;
                }

                $this->postTransferLine($import, $accounts[$sheet], $row);
                $summary['transfers_unpaired']++;
            } else {
                $this->ledger->post([
                    ...($carried[$index] ?? []),
                    ...$this->lineAttributes($import, $accounts[$sheet], $row),
                    'ledger_category_id' => $categoryId,
                ]);
            }

            $summary['sheets'][$sheet]['posted']++;
            $summary['posted']++;
        }

        foreach ($pairs['paired'] as $pairNumber => $pair) {
            $out = $pair['out']['index'];
            $in = $pair['in']['index'];

            if (isset($posted[$out]) && isset($posted[$in])) {
                // Both legs were counted as skipped above.
                continue;
            }

            if (isset($posted[$out]) || isset($posted[$in])) {
                $leg = isset($posted[$out]) ? $pair['in'] : $pair['out'];
                $this->postTransferLine($import, $accounts[$leg['sheet']], $leg);
                $summary['transfers_unpaired']++;
                $summary['sheets'][$leg['sheet']]['posted']++;
                $summary['posted']++;

                continue;
            }

            $count = isset($claims[$pairNumber]) ? 'skipped' : 'posted';

            if ($count === 'posted') {
                $this->postTransferPair($import, $accounts, $pair);
                $summary['transfers_paired']++;
            } else {
                $this->adoptImportedTransfer($import, $claims[$pairNumber], $pair);
            }

            $summary['sheets'][$pair['from_sheet']][$count]++;
            $summary['sheets'][$pair['to_sheet']][$count]++;
            $summary[$count] += 2;
        }

        $summary['marked_paid'] = $this->markImportedHistoryAsPaid($import, $rows);
        $summary['opening_notes'] = [
            ...$openings['notes'],
            ...$this->removedOpeningNotes($import->year, $openings['superseded'], $this->closingBefore(...)),
        ];

        return $summary;
    }

    /**
     * The accounts already on the books for the loaded sheets.
     *
     * @param  array<string, array{type: PRFFinancialAccountType}>  $sheets
     * @return array<string, FinancialAccount> keyed by sheet name
     */
    private function existingAccounts(array $sheets): array
    {
        $accounts = [];

        foreach ($sheets as $sheetName => $sheet) {
            $account = FinancialAccount::query()->active()->where('type', $sheet['type'])->orderBy('id')->first();

            if ($account !== null) {
                $accounts[$sheetName] = $account;
            }
        }

        return $accounts;
    }

    /**
     * What to do with the opening balances of every loaded account, worked out without writing
     * anything. An account with earlier entries already carries its balance, so nothing is posted, an
     * opening imported for this year goes, and a different figure is reported. An opening set by hand
     * for this year stands over the workbook's. An older year supersedes the imported openings of
     * later years.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, FinancialAccount>  $accounts
     * @return array{held: array<int, true>, superseded: list<LedgerEntry>, notes: list<string>, blocked: list<string>}
     */
    private function planOpenings(int $year, array $rows, array $accounts): array
    {
        $plan = ['held' => [], 'superseded' => [], 'notes' => [], 'blocked' => []];
        $category = LedgerCategory::query()->where('code', 'opening_balance')->first();
        $amounts = [];
        $indexes = [];
        // Accounts this workbook has something to book on, to stand in place of what it replaces.
        $replaced = [];

        foreach ($rows as $row) {
            $account = $accounts[$row['sheet']] ?? null;

            if ($account !== null && $row['kind'] !== 'unmapped') {
                $replaced[$account->id] = true;
            }

            if ($row['kind'] !== 'opening' || $account === null) {
                continue;
            }

            $amounts[$account->id] = ($amounts[$account->id] ?? 0) + ($row['amount'] * $row['flow']->sign());
            $indexes[$account->id][] = $row['index'];
        }

        $start = Carbon::create($year, 1, 1)->startOfDay();
        $isImported = fn(LedgerEntry $line): bool => str_starts_with((string) $line->source_key, 'import:');

        // Sheets may share an account.
        foreach (collect($accounts)->unique('id') as $account) {
            $amount = $amounts[$account->id] ?? null;
            $carried =
                $amount !== null
                && $account->ledgerEntries()->whereDate('transacted_on', '<', $start->toDateString())->exists();
            $hold = $carried;

            if ($carried) {
                $books = $this->closingBefore($account, $year);

                if ($books !== $amount) {
                    $plan['notes'][] = sprintf(
                        '%s: Workbook opens at %s; the books close at %s; %s unexplained.',
                        $account->name,
                        number_format($amount),
                        number_format($books),
                        number_format(abs($amount - $books)),
                    );
                }
            }

            /** @var Collection<int, LedgerEntry> $lines */
            $lines = $category === null
                ? new Collection()
                : $account
                    ->ledgerEntries()
                    ->where('ledger_category_id', $category->id)
                    ->whereDate('transacted_on', '>=', $start->toDateString())
                    ->orderBy('transacted_on')
                    ->get();

            $setByHand = $lines->contains(
                fn(LedgerEntry $line): bool => !$isImported($line) && $line->transacted_on->year === $year,
            );

            // Set by hand to a figure that needed no line.
            if (!$setByHand && $account->opening_set_on?->year === $year) {
                $setByHand = true;

                if ($amount !== null && !$carried) {
                    $hold = true;
                    $plan['notes'][] =
                        "{$account->name}: an opening balance was set by hand for {$year}, so the workbook's "
                        . number_format($amount)
                        . ' is not posted.';
                }
            }

            foreach ($lines as $line) {
                $date = $line->transacted_on->format('j F Y');
                $figure = number_format($line->signed_amount);
                $sameYear = $line->transacted_on->year === $year;

                if ($isImported($line)) {
                    if (!$sameYear && !isset($replaced[$account->id])) {
                        $plan['notes'][] = "{$account->name}: the imported opening balance of {$figure} on {$date} is kept, as the {$year} workbook has nothing to book in its place.";
                    } elseif (!$sameYear || $carried || $setByHand) {
                        $plan['superseded'][] = $line;
                        $reason = match (true) {
                            !$sameYear => "as the {$year} workbook is older.",
                            $carried => 'as the books already carry the balance.',
                            default => 'as an opening balance set by hand for the year stands.',
                        };
                        $plan['notes'][] = "{$account->name}: the imported opening balance of {$figure} on {$date} is removed, {$reason}";
                    }
                } elseif (!$sameYear) {
                    if ($account->ledgerEntries()->whereDate(
                        'transacted_on',
                        '<',
                        $line->transacted_on->toDateString(),
                    )->exists()) {
                        $plan['notes'][] = "{$account->name}: an opening balance of {$figure} was set by hand on {$date}, against the books as they stood then. Set it again if this import changes the {$year} figures.";
                    }
                } elseif ($amount !== null) {
                    $hold = true;
                    $plan['notes'][] =
                        "{$account->name}: an opening balance of {$figure} was set by hand on {$date}, so the workbook's "
                        . number_format($amount)
                        . ' is not posted.';
                }
            }

            if ($hold) {
                /** @var list<int> $held */
                $held = $indexes[$account->id];
                $plan['held'] += array_fill_keys($held, true);
            }
        }

        return $plan;
    }

    /**
     * The rows that would go onto the books: not held back, and not already there.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array{held: array<int, true>, superseded: list<LedgerEntry>}  $openings
     * @param  array<int, LedgerEntry>  $posted
     * @param  list<array<string, mixed>>  $pairs
     * @param  array<int, int>  $claims
     * @return array<int, array<string, mixed>> keyed by row index
     */
    private function addedRows(array $rows, array $openings, array $posted, array $pairs, array $claims): array
    {
        $adds = array_diff_key($rows, $openings['held'], $this->withoutSuperseded($posted, $openings['superseded']));

        foreach (array_keys($claims) as $pair) {
            unset($adds[$pairs[$pair]['out']['index']], $adds[$pairs[$pair]['in']['index']]);
        }

        return $adds;
    }

    /**
     * An opening set by hand is worked out from the books as they stood (see SetOpeningBalanceJob),
     * so money added or changed before its date would be counted twice. Such an import is refused.
     *
     * @param  array{held: array<int, true>, superseded: list<LedgerEntry>, notes: list<string>, blocked: list<string>}  $plan
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, FinancialAccount>  $accounts
     * @param  array<int, LedgerEntry>  $posted
     * @param  array<int, LedgerEntry>  $corrected
     * @param  list<array<string, mixed>>  $pairs
     * @param  array<int, int>  $claims
     * @return array{held: array<int, true>, superseded: list<LedgerEntry>, notes: list<string>, blocked: list<string>}
     */
    private function blockRowsBeforeHandSetOpenings(
        array $plan,
        int $year,
        array $rows,
        array $accounts,
        array $posted,
        array $corrected,
        array $pairs,
        array $claims,
    ): array {
        $category = LedgerCategory::query()->where('code', 'opening_balance')->first();
        $adds = $this->addedRows($rows, $plan, $posted, $pairs, $claims);

        foreach (collect($accounts)->unique('id') as $account) {
            $line = $category === null
                ? null
                : $account
                    ->ledgerEntries()
                    ->where('ledger_category_id', $category->id)
                    ->where(
                        fn($lines) => $lines->whereNull('source_key')->orWhere('source_key', 'not like', 'import:%'),
                    )
                    ->orderByDesc('transacted_on')
                    ->first();

            // A figure that needed no line is remembered on the account instead.
            $setOn = collect([$line?->transacted_on, $account->opening_set_on])->filter()->max();

            if ($setOn === null) {
                continue;
            }

            $limit = $setOn->toDateString();
            $countedTwice = collect($adds)->contains(function (array $row, int $index) use (
                $account,
                $accounts,
                $corrected,
                $limit,
            ): bool {
                if ($row['kind'] === 'unmapped' || ($accounts[$row['sheet']] ?? null)?->id !== $account->id) {
                    return false;
                }

                $before = $corrected[$index] ?? null;

                // A correction of the wording alone leaves the money as it was.
                if (
                    $before !== null
                    && (int) $before->financial_account_id === $account->id
                    && $before->transacted_on->toDateString() === $row['date']->toDateString()
                    && $before->flow === $row['flow']
                    && (int) $before->amount === $row['amount']
                ) {
                    return false;
                }

                return (
                    $row['date']->toDateString() < $limit
                    || $before !== null
                    && $before->transacted_on->toDateString() < $limit
                );
            });

            if (!$countedTwice) {
                continue;
            }

            $remedy =
                $line !== null && $line->transacted_on->toDateString() === $limit
                    ? "Delete that opening balance in the cashbook, import {$year}, then set it again if it is still needed."
                    : "Set it again for that date with a different figure, delete the line this posts, import {$year}, then set it again.";

            $blocker =
                "{$account->name}: an opening balance was set by hand on {$setOn->format(
                    'j F Y',
                )}, and the {$year} workbook "
                . "has rows dated before it, so importing {$year} would count the money twice. {$remedy}";
            $plan['blocked'][] = $blocker;
            $plan['notes'][] = $blocker;
        }

        return $plan;
    }

    /**
     * How each newer year's removed opening compares with what the books close at before that year.
     *
     * @param  list<LedgerEntry>  $superseded
     * @param  Closure(FinancialAccount, int): int  $closing
     * @return list<string>
     */
    private function removedOpeningNotes(int $year, array $superseded, Closure $closing): array
    {
        $notes = [];
        $newer = collect($superseded)
            ->filter(fn(LedgerEntry $line): bool => $line->transacted_on->year > $year)
            ->groupBy(fn(LedgerEntry $line): string => $line->financial_account_id . '|' . $line->transacted_on->year);

        foreach ($newer as $lines) {
            $account = $lines->first()->financialAccount()->firstOrFail();
            $openingYear = $lines->first()->transacted_on->year;
            $removed = (int) $lines->sum(fn(LedgerEntry $line): int => $line->signed_amount);
            $books = $closing($account, $openingYear);

            if ($books !== $removed) {
                $notes[] = sprintf(
                    '%s: The removed %d opening was %s; the books close %d at %s; %s unexplained.',
                    $account->name,
                    $openingYear,
                    number_format($removed),
                    $openingYear - 1,
                    number_format($books),
                    number_format(abs($removed - $books)),
                );
            }
        }

        return $notes;
    }

    /**
     * The account's balance at 31 December of the year before $year.
     */
    private function closingBefore(FinancialAccount $account, int $year): int
    {
        return (int) FinancialAccount::query()
            ->withBalance(Carbon::create($year - 1, 12, 31))
            ->whereKey($account->id)
            ->firstOrFail()
            ->balance;
    }

    /**
     * @param  array<int, LedgerEntry>  $matched
     * @param  list<LedgerEntry>  $superseded
     * @return array<int, LedgerEntry>
     */
    private function withoutSuperseded(array $matched, array $superseded): array
    {
        $ids = array_map(fn(LedgerEntry $line): int => $line->id, $superseded);

        return array_filter($matched, fn(LedgerEntry $line): bool => !in_array($line->id, $ids, true));
    }

    /**
     * A requisition approved on or before this workbook's latest row was paid out in the workbook,
     * so it is not awaiting payout. Re-uploading an older workbook marks nothing newer than it. One
     * the treasurer has unmarked is left alone.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string> ulids of the requisitions marked
     */
    private function markImportedHistoryAsPaid(LedgerImport $import, array $rows): array
    {
        // Only movements that go onto the books say how far the workbook reaches: an opening
        // balance pays nothing, posted or not.
        $latest = collect($rows)
            ->reject(fn(array $row): bool => in_array($row['kind'], ['unmapped', 'opening'], true))
            ->map(fn(array $row): ?string => $row['date'] instanceof Carbon ? $row['date']->toDateString() : null)
            ->filter()
            ->max();

        if ($latest === null) {
            return [];
        }

        $requisitions = Requisition::query()
            ->awaitingDisbursement()
            ->whereNull('payout_confirmed_due_at')
            ->whereDate('approved_at', '<=', Carbon::parse($latest)->toDateString())
            ->lockForUpdate()
            ->get()
            // Checked again under the lock: a payout booked while this waited for it is not seen above.
            ->reject(fn(Requisition $requisition): bool => $requisition->ledgerEntries()->exists());

        foreach ($requisitions as $requisition) {
            $requisition->update(['paid_outside_ledger_at' => now()]);

            activity()
                ->performedOn($requisition)
                ->withProperties(['ledger_import' => $import->ulid])
                ->log('Marked as paid before the cashbook by an import');
        }

        return $requisitions->pluck('ulid')->values()->all();
    }

    /**
     * Transfers already on the books without a remembered row (recorded by hand, or imported
     * before rows were remembered). Each stands for one pair only, so two identical transfers on
     * one day stay two.
     *
     * @param  array<string, FinancialAccount>  $accounts
     * @param  list<array<string, mixed>>  $pairs
     * @param  array<int, LedgerEntry>  $matched
     * @return array<int, int> pair number => transfer id
     */
    private function claimExistingTransfers(array $accounts, array $pairs, array $matched): array
    {
        $claims = [];

        foreach ($pairs as $number => $pair) {
            $from = $accounts[$pair['from_sheet']] ?? null;
            $to = $accounts[$pair['to_sheet']] ?? null;

            if (
                $from === null
                || $to === null
                || isset($matched[$pair['out']['index']])
                || isset($matched[$pair['in']['index']])
            ) {
                continue;
            }

            $id = AccountTransfer::query()
                ->where('from_financial_account_id', $from->id)
                ->where('to_financial_account_id', $to->id)
                ->where('amount', $pair['amount'])
                ->whereDate('transferred_on', $pair['transferred_on'])
                ->whereNotIn('id', array_values($claims))
                // Transfers whose lines already stand for a workbook row were matched by that row.
                ->whereDoesntHave('ledgerEntries', fn($lines) => $lines->whereNotNull('import_fingerprint'))
                ->orderBy('id')
                ->value('id');

            if ($id !== null) {
                $claims[$number] = (int) $id;
            }
        }

        return $claims;
    }

    /**
     * Live lines earlier imports posted from the uploaded sheets that no row accounts for: the row
     * was deleted, or changed too much to be recognised. Lines of rows that are still there but
     * can't be read or booked are left out.
     *
     * A line is voidable only when it can't be one of those rows: its sheet was read in full, and a
     * line without a remembered row sits on an account no other sheet books to. Without a remembered
     * row, only lines this year's workbook imported are considered; lines entered in the app never.
     *
     * @param  array<string, mixed>  $parsed
     * @param  array<string, FinancialAccount>  $accounts
     * @param  array<int, LedgerEntry>  $matched
     * @param  array<int, int>  $claims
     * @return list<array{line: LedgerEntry, listing: array<string, mixed>}>
     */
    private function unaccountedLines(int $year, array $parsed, array $accounts, array $matched, array $claims): array
    {
        $matchedIds = array_map(fn(LedgerEntry $line): int => $line->id, array_values($matched));

        // Rows still in the workbook that can't be booked as they stand.
        $unbookable = [];
        $doubtfulSheets = [];
        foreach ($parsed['skipped'] as $skipped) {
            if ($skipped['reason'] !== 'TOTAL row') {
                $unbookable[self::normaliseLabel($skipped['sheet']) . '|' . $skipped['row']] = true;
                $doubtfulSheets[$skipped['sheet']] = true;
            } elseif ($skipped['dated'] ?? false) {
                $doubtfulSheets[$skipped['sheet']] = true;
            }
        }
        foreach ($parsed['rows'] as $row) {
            if ($row['kind'] === 'unmapped') {
                $unbookable[self::normaliseLabel($row['sheet']) . '|' . $row['row']] = true;
                $doubtfulSheets[$row['sheet']] = true;
            }
        }

        // Sheets that book to one account can't tell their older lines apart.
        $typeValue = fn(mixed $type): int => $type instanceof PRFFinancialAccountType ? $type->value : (int) $type;
        $configured = array_count_values(array_map(
            $typeValue,
            array_values((array) config('prf.finance.import.sheets', [])),
        ));
        $loaded = array_count_values(array_map(fn(array $sheet): int => $typeValue(
            $sheet['type'],
        ), array_values($parsed['sheets'])));

        $found = [];

        foreach (array_keys($parsed['sheets']) as $sheetName) {
            $sheet = self::normaliseLabel($sheetName);
            $account = $accounts[$sheetName] ?? null;
            $type = $typeValue($parsed['sheets'][$sheetName]['type']);
            $sharedAccount = ($configured[$type] ?? 0) > 1 || ($loaded[$type] ?? 0) > 1;

            $lines = LedgerEntry::query()
                ->where(function ($query) use ($year, $sheet, $account): void {
                    // Sheet names may hold LIKE wildcards. The escape is named because SQLite has no default.
                    $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $sheet);
                    $query->whereRaw("import_row_key like ? escape '!'", ["{$year}|{$escaped}|%"]);

                    if ($account !== null) {
                        $query->orWhere(fn($legacy) => $legacy
                            ->whereNull('import_fingerprint')
                            ->where('financial_account_id', $account->id)
                            ->whereYear('transacted_on', $year)
                            ->whereIn(
                                'ledger_import_id',
                                LedgerImport::withTrashed()->where('year', $year)->select('id'),
                            ));
                    }
                })
                ->orderBy('transacted_on')
                ->orderBy('id')
                ->get();

            foreach ($lines as $line) {
                $rowNumber = explode('|', (string) $line->import_row_key)[2] ?? null;

                if (
                    in_array($line->id, $matchedIds, true)
                    || $line->account_transfer_id !== null && in_array((int) $line->account_transfer_id, $claims, true)
                    || $rowNumber !== null && isset($unbookable[$sheet . '|' . $rowNumber])
                ) {
                    continue;
                }

                $found[$line->id] ??= [
                    'line' => $line,
                    'listing' => [
                        'sheet' => $sheetName,
                        'date' => $line->transacted_on->toDateString(),
                        'amount' => $line->amount,
                        'flow' => $line->flow->getLabel(),
                        'counterparty' => $line->counterparty,
                        'receipt_number' => $line->receipt_number,
                        'receipt_sent' => $line
                            ->receiptDeliveries()
                            ->where('status', '!=', PRFDeliveryStatus::FAILED->value)
                            ->exists(),
                        // It may be one of the rows we couldn't book, or another sheet's.
                        'voidable' => !isset($doubtfulSheets[$sheetName]) && ($rowNumber !== null || !$sharedAccount),
                    ],
                ];
            }
        }

        return array_values($found);
    }

    /**
     * Match parsed rows to the lines earlier imports posted. Unchanged rows are found by their
     * content, first where they were and then anywhere on the sheet, so inserting a row does not
     * disturb the ones below it. A line at the same row that still agrees on two of date, amount
     * and wording is that row, corrected.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{posted: array<int, LedgerEntry>, corrected: array<int, LedgerEntry>}
     */
    private function matchPostedLines(int $year, array $rows): array
    {
        $lines = LedgerEntry::withTrashed()
            ->where('import_row_key', 'like', $year . '|%')
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $posted = [];
        $take = function (int $index, LedgerEntry $line) use (&$posted, $lines): void {
            $posted[$index] = $line;
            $lines->forget($line->id);
        };

        // Live lines at their own row, then live lines that moved, then deleted lines, which only
        // ever stand for the row they came from.
        foreach (['here', 'moved', 'deleted'] as $pass) {
            foreach ($rows as $index => $row) {
                if (isset($posted[$index])) {
                    continue;
                }

                $rowKey = $this->rowReference($year, $row);
                $onSheet = $year . '|' . self::normaliseLabel($row['sheet']) . '|';
                $fingerprints = [$this->fingerprint($row), $this->fingerprint($row, escaped: false)];

                $line = $lines->first(
                    fn(LedgerEntry $line): bool => (
                        in_array($line->import_fingerprint, $fingerprints, true)
                        && $line->trashed() === ($pass === 'deleted')
                        && (
                            $pass === 'moved'
                                ? str_starts_with((string) $line->import_row_key, $onSheet)
                                : $line->import_row_key === $rowKey
                        )
                    ),
                );

                if ($line !== null) {
                    $take($index, $line);
                }
            }
        }

        // Lines imported before rows were remembered are known only by their content key.
        foreach ($rows as $index => $row) {
            if (isset($posted[$index])) {
                continue;
            }

            $line = LedgerEntry::withTrashed()
                ->whereNull('import_fingerprint')
                ->where('source_key', $this->contentKey($row))
                ->first();

            if ($line !== null) {
                $posted[$index] = $line;
            }
        }

        $corrected = [];

        foreach ($rows as $index => $row) {
            if (isset($posted[$index]) || $row['kind'] === 'unmapped') {
                continue;
            }

            $rowKey = $this->rowReference($year, $row);
            $line = $lines->first(
                fn(LedgerEntry $line): bool => (
                    $line->import_row_key === $rowKey
                    && !$line->trashed()
                    && (
                        $this->isSameRow((string) $line->import_fingerprint, $this->fingerprint($row))
                        || $this->isSameRow(
                            (string) $line->import_fingerprint,
                            $this->fingerprint($row, escaped: false),
                        )
                    )
                ),
            );

            if ($line !== null) {
                $corrected[$index] = $line;
                $lines->forget($line->id);
            }
        }

        return ['posted' => $posted, 'corrected' => $corrected];
    }

    private function isSameRow(string $before, string $after): bool
    {
        [$date, $flow, $amount, $words] = array_pad(explode('|', $before), 4, '');
        [$newDate, $newFlow, $newAmount, $newWords] = explode('|', $after);

        return (
            (
                (int) ($date === $newDate)
                + (int) ($flow === $newFlow && $amount === $newAmount)
                + (int) ($words === $newWords)
            ) >= 2
        );
    }

    /**
     * A correction that moves no money, names the same person and doesn't change whether the line
     * is receipted keeps the line and its receipt number.
     *
     * @param  array<string, mixed>  $row
     */
    private function canAmend(LedgerEntry $line, array $row, FinancialAccount $account, ?int $categoryId): bool
    {
        if ($row['kind'] === 'transfer' || $categoryId === null) {
            return false;
        }

        $receipted =
            $row['flow'] === PRFLedgerFlow::RECEIPT
            && LedgerCategory::query()->find($categoryId)?->kind === PRFLedgerCategoryKind::INCOME;

        return (
            $receipted === ($line->receipt_number !== null)
            && (int) $line->financial_account_id === (int) $account->id
            && $line->flow === $row['flow']
            && $line->amount === $row['amount']
            && $line->transacted_on->isSameDay($row['date'])
            && self::normaliseLabel($line->counterparty) === self::normaliseLabel($row['counterparty'])
        );
    }

    /**
     * Take a superseded line off the books. It is kept, with its receipt number, but no longer
     * stands for any workbook row.
     */
    private function retireLine(LedgerEntry $line): void
    {
        $line->forgetImportedRow();
        $line->delete();
    }

    /**
     * A transfer can't be corrected one leg at a time: remove it, so that every row of it still in
     * the workbook is posted again. Lines no row accounts for, and those of rows that can't be booked
     * as they stand, are put back on their own.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<int, LedgerEntry>  $posted
     * @param  array<int, LedgerEntry>  $corrected
     * @param  array<int, LedgerEntry>  $void  lines the treasurer chose to remove, keyed by id
     */
    private function retireTransfer(int $transferId, array $rows, array &$posted, array $corrected, array $void): void
    {
        $lines = LedgerEntry::query()->where('account_transfer_id', $transferId)->get();
        $correctedIds = array_map(fn(LedgerEntry $line): int => $line->id, $corrected);
        $keep = [];
        foreach ($lines as $line) {
            $index = null;

            foreach ($posted as $candidate => $match) {
                if ($match->id === $line->id) {
                    $index = $candidate;
                }
            }

            if ($index !== null) {
                unset($posted[$index]);
            }

            $unbookable = $index !== null && $rows[$index]['kind'] === 'unmapped';

            if (
                $unbookable
                || $index === null && !isset($void[$line->id]) && !in_array($line->id, $correctedIds, true)
            ) {
                $keep[] = Arr::except(
                    Arr::only($line->getAttributes(), $line->getFillable()),
                    [
                        'ulid',
                        'account_transfer_id',
                        'source_key',
                    ],
                );
            }

            $line->forgetImportedRow();
        }

        AccountTransfer::query()->find($transferId)?->delete();

        foreach ($keep as $index => $attributes) {
            $this->ledger->post([...$attributes, 'source_key' => "import:kept:{$transferId}:{$index}"]);
        }
    }

    /**
     * A claimed transfer that an earlier import posted, before rows were remembered, now stands for
     * the pair's rows, so a later correction replaces it. One entered by hand is only matched.
     *
     * @param  array<string, mixed>  $pair
     */
    private function adoptImportedTransfer(LedgerImport $import, int $transferId, array $pair): void
    {
        $legs = LedgerEntry::query()
            ->where('account_transfer_id', $transferId)
            ->where('ledger_category_id', $this->chart->transfer()->id)
            ->get();

        if (
            $legs->count() !== 2
            || $legs->where('flow', PRFLedgerFlow::PAYMENT)->count() !== 1
            || $legs->contains(fn(LedgerEntry $leg): bool => $leg->ledger_import_id === null)
        ) {
            return;
        }

        foreach ($legs as $leg) {
            $row = $leg->flow === PRFLedgerFlow::PAYMENT ? $pair['out'] : $pair['in'];

            $leg->updateQuietly([
                'import_row_key' => $this->rowReference($import->year, $row),
                'import_fingerprint' => $this->fingerprint($row),
            ]);
        }
    }

    /**
     * What the treasurer sees for a row's category in the preview: the category name when it
     * exists, the name they typed for a new one, or "Unmapped".
     *
     * @param  array<string, mixed>  $row
     */
    private function categoryLabel(array $row): string
    {
        $code = $row['category_code'];

        if (!is_string($code)) {
            return 'Unmapped';
        }

        if (str_starts_with($code, 'new:')) {
            return 'New: ' . ucwords(substr($code, strlen('new:')));
        }

        return $this->categoryNames[$code] ??= $this->findCategory($code)?->name ?? $code;
    }

    /**
     * Run the callback on a local file of the import's workbook: a temporary copy of the upload,
     * removed afterwards, or the absolute path the CLI was given.
     *
     * @template TResult
     *
     * @param  Closure(string): TResult  $callback
     * @return TResult
     */
    public function withWorkbook(LedgerImport $import, Closure $callback): mixed
    {
        $disk = LedgerImport::disk();
        $filePath = (string) $import->file_path;

        if ($filePath !== '' && $disk->exists($filePath)) {
            $copy = (string) tempnam(sys_get_temp_dir(), 'workbook');

            try {
                $stream = $disk->readStream($filePath);
                $written = is_resource($stream) ? file_put_contents($copy, $stream) : false;

                if ($written === false || $written !== $disk->size($filePath)) {
                    throw new RuntimeException("Import file could not be read: {$filePath}");
                }

                return $callback($copy);
            } finally {
                @unlink($copy);
            }
        }

        if (is_file($filePath)) {
            return $callback($filePath);
        }

        throw new RuntimeException("Import file not found: {$filePath}");
    }

    /**
     * @return array{rows: list<array<string, mixed>>, sheets: array<string, array{type: PRFFinancialAccountType}>, skipped: list<array{sheet: string, row: int, reason: string, dated?: bool}>, unmapped: array<string, array{label: string, count: int, sheets: list<string>, example: string|null}>}
     */
    private function parse(string $path, int $year, array $mapping): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("Workbook not found: {$path}");
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);

        $configured = [];
        foreach ((array) config('prf.finance.import.sheets', []) as $pattern => $type) {
            $configured[self::normaliseLabel(str_replace('{year}', (string) $year, (string) $pattern))] = $type;
        }

        $toLoad = [];
        foreach ($reader->listWorksheetNames($path) as $name) {
            $normalised = self::normaliseLabel($name);

            if ($normalised === 'handover') {
                continue;
            }

            if (isset($configured[$normalised]) && !isset($toLoad[$name])) {
                $type = $configured[$normalised];
                $toLoad[$name] = $type instanceof PRFFinancialAccountType
                    ? $type
                    : PRFFinancialAccountType::from((int) $type);
            }
        }

        if ($toLoad === []) {
            throw new RuntimeException(
                'No cashbook sheets found. Expected: '
                    . implode(', ', array_keys((array) config('prf.finance.import.sheets', []))),
            );
        }

        $reader->setLoadSheetsOnly(array_keys($toLoad));
        $book = $reader->load($path);

        $parsed = ['rows' => [], 'sheets' => [], 'skipped' => [], 'unmapped' => []];

        foreach ($toLoad as $sheetName => $type) {
            $sheet = $book->getSheetByName($sheetName);

            if (!$sheet instanceof Worksheet) {
                continue;
            }

            $parsed['sheets'][$sheetName] = ['type' => $type];
            $this->parseSheet($parsed, $sheet, $sheetName, $type, $year, $mapping);
        }

        $book->disconnectWorksheets();

        // Identical movements on the same sheet and day are told apart by their order.
        $seen = [];
        foreach ($parsed['rows'] as $index => $row) {
            $identity = $this->identity($row);
            $parsed['rows'][$index]['occurrence'] = $seen[$identity] = ($seen[$identity] ?? 0) + 1;
            $parsed['rows'][$index]['index'] = $index;
        }

        // An M-Shwari movement with no label and no other leg is the treasurer's call, never income.
        $paired = [];
        foreach ($this->pairTransfers($parsed['rows'])['paired'] as $pair) {
            $paired[$pair['out']['index']] = true;
            $paired[$pair['in']['index']] = true;
        }

        foreach ($parsed['rows'] as $index => $row) {
            if (($row['needs_choice'] ?? false) && !isset($paired[$index])) {
                $parsed['rows'][$index]['kind'] = 'unmapped';
                $parsed['rows'][$index]['category_code'] = null;
                $this->trackUnmapped($parsed['unmapped'], $row);
            }
        }

        return $parsed;
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, sheets: array<string, array{type: PRFFinancialAccountType}>, skipped: list<array{sheet: string, row: int, reason: string, dated?: bool}>, unmapped: array<string, array{label: string, count: int, sheets: list<string>, example: string|null}>}  $parsed
     * @param  array<string, string|array<string, mixed>>  $mapping
     */
    private function parseSheet(
        array &$parsed,
        Worksheet $sheet,
        string $sheetName,
        PRFFinancialAccountType $type,
        int $year,
        array $mapping,
    ): void {
        $columns = $this->detectColumns($sheet);
        $highestRow = $sheet->getHighestRow();
        $lastDate = null;

        for ($rowNumber = 3; $rowNumber <= $highestRow; $rowNumber++) {
            $rawReceipts = $this->cellValue($sheet, $columns['receipts'], $rowNumber);
            $rawPayments = $this->cellValue($sheet, $columns['payments'], $rowNumber);
            $receipts = $this->parseAmount($rawReceipts);
            $payments = $this->parseAmount($rawPayments);
            $unreadable = $this->isUnreadableAmount($rawReceipts) || $this->isUnreadableAmount($rawPayments);

            if ($receipts === null && $payments === null && !$unreadable) {
                continue;
            }

            $counterparty = $this->cellText($sheet, $columns['counterparty'], $rowNumber);
            $description = $this->cellText($sheet, $columns['description'], $rowNumber);
            $reference = $this->cellText($sheet, $columns['reference'], $rowNumber);
            $label = $columns['desk'] === null ? null : $this->cellText($sheet, $columns['desk'], $rowNumber);

            foreach ([$counterparty, $description, $reference, $label] as $text) {
                if ($text !== null && str_starts_with(self::normaliseLabel($text), 'total')) {
                    $rawDate = $this->cellValue($sheet, $columns['date'], $rowNumber);
                    $parsed['skipped'][] = [
                        'sheet' => $sheetName,
                        'row' => $rowNumber,
                        'reason' => 'TOTAL row',
                        // A dated one may be a payment to "Total ..." and not a summary.
                        'dated' => $this->parseDate($rawDate, $sheet, $columns['date'], $rowNumber) !== null,
                    ];

                    continue 2;
                }
            }

            if ($unreadable) {
                $parsed['skipped'][] = [
                    'sheet' => $sheetName,
                    'row' => $rowNumber,
                    'reason' => 'Could not read the amount',
                ];
            }

            $cell = [
                'sheet' => $sheetName,
                'row' => $rowNumber,
                'counterparty' => $counterparty,
                'description' => $description,
                'reference' => $reference,
                'label' => $label,
            ];

            if ($this->isOpeningBalance($rowNumber, $counterparty, $description, $label)) {
                // An opening balance is the net of the row, dated 1 January.
                $net = ($receipts ?? 0) - ($payments ?? 0);

                if ($net !== 0) {
                    $parsed['rows'][] = [
                        ...$cell,
                        'date' => Carbon::create($year, 1, 1)->startOfDay(),
                        'description' => $description ?? 'Opening balance',
                        'amount' => abs($net),
                        'flow' => $net > 0 ? PRFLedgerFlow::RECEIPT : PRFLedgerFlow::PAYMENT,
                        'normalised' => 'opening_balance',
                        'kind' => 'opening',
                        'category_code' => 'opening_balance',
                        'date_inherited' => false,
                        'slot' => 'o',
                    ];
                }

                continue;
            }

            $rawDate = $this->cellValue($sheet, $columns['date'], $rowNumber);
            $date = $this->parseDate($rawDate, $sheet, $columns['date'], $rowNumber);
            $dateInherited = false;
            $blankDate = $rawDate === null || in_array(trim((string) $this->scalar($rawDate)), ['', '-', '"'], true);

            // A date that is wrong is listed, and the rows under it are not dated by guesswork.
            if (!$blankDate && (!$date instanceof Carbon || $date->year !== $year)) {
                $parsed['skipped'][] = [
                    'sheet' => $sheetName,
                    'row' => $rowNumber,
                    'reason' => $date instanceof Carbon
                        ? "Date {$date->toDateString()} is outside {$year}"
                        : 'Could not read the date',
                ];
                $lastDate = null;

                continue;
            }

            // The treasurer leaves the date blank on follow-on rows of the same day.
            if (!$date instanceof Carbon && $lastDate instanceof Carbon) {
                $date = $lastDate->copy();
                $dateInherited = true;
            }

            if (!$date instanceof Carbon) {
                $parsed['skipped'][] = ['sheet' => $sheetName, 'row' => $rowNumber, 'reason' => 'No date'];

                continue;
            }

            $lastDate = $date;

            // A row can carry both a receipt and a payment (e.g. a refund and its charge).
            foreach ([
                [$receipts, PRFLedgerFlow::RECEIPT, 'r'],
                [$payments, PRFLedgerFlow::PAYMENT, 'p'],
            ] as [$amount, $flow, $slot]) {
                if ($amount === null) {
                    continue;
                }

                if ($amount < 0) {
                    $amount = abs($amount);
                    $flow = $flow === PRFLedgerFlow::RECEIPT ? PRFLedgerFlow::PAYMENT : PRFLedgerFlow::RECEIPT;
                }

                $this->classify(
                    $parsed,
                    [
                        ...$cell,
                        'date' => $date,
                        'amount' => $amount,
                        'flow' => $flow,
                        'date_inherited' => $dateInherited,
                        'slot' => $slot,
                    ],
                    $type,
                    $mapping,
                );
            }
        }
    }

    /**
     * Decide the category of one cashbook movement and add it to the parsed rows.
     *
     * @param  array{rows: list<array<string, mixed>>, sheets: array<string, array{type: PRFFinancialAccountType}>, skipped: list<array{sheet: string, row: int, reason: string, dated?: bool}>, unmapped: array<string, array{label: string, count: int, sheets: list<string>, example: string|null}>}  $parsed
     * @param  array<string, mixed>  $row
     * @param  array<string, string|array<string, mixed>>  $mapping
     */
    private function classify(array &$parsed, array $row, PRFFinancialAccountType $type, array $mapping): void
    {
        $labelNorm = self::normaliseLabel($row['label']);
        $descNorm = self::normaliseLabel($row['description']);
        $key = self::rowKey($row['label'], $row['description'], $row['counterparty']);
        $row['normalised'] = $key;
        $row['kind'] = 'mapped';
        $row['category_code'] = null;

        $explicit = $this->lookupCode($key, $mapping, configured: false);

        // Transaction charges: the whole description says "charges", or the desk is the charges line.
        if (
            $explicit === null
            && (
                preg_match('/^(transaction |bank |m-?pesa |mpesa )?charges?$/', $descNorm) === 1
                || str_contains($labelNorm, 'transaction cost')
                || str_contains($labelNorm, 'charges')
            )
        ) {
            $row['category_code'] = 'charge.transaction_costs';
            $parsed['rows'][] = $row;

            return;
        }

        if ($explicit === null) {
            foreach (self::TRANSFER_LABELS as $transferLabel) {
                if (str_contains($labelNorm, $transferLabel) || str_contains($descNorm, $transferLabel)) {
                    $row['kind'] = 'transfer';
                    $row['category_code'] = 'transfer';
                    $parsed['rows'][] = $row;

                    return;
                }
            }
        }

        $code = $explicit ?? $this->lookupCode($key, $mapping);

        // M-Shwari has no desk column. Interest is income; anything else unlabelled is most likely
        // money moved in or out, so it looks for its other leg and is otherwise left to the treasurer.
        if ($code === null && $type === PRFFinancialAccountType::MSHWARI && $labelNorm === '') {
            if ($row['flow'] === PRFLedgerFlow::RECEIPT && str_contains($descNorm, 'interest')) {
                $code = 'income.interest';
            } else {
                $code = 'transfer';
                $row['needs_choice'] = true;
            }
        }

        if ($code === null) {
            $row['kind'] = 'unmapped';
            $parsed['rows'][] = $row;
            $this->trackUnmapped($parsed['unmapped'], $row);

            return;
        }

        if ($code === 'transfer') {
            $row['kind'] = 'transfer';
            $row['category_code'] = 'transfer';
            $parsed['rows'][] = $row;

            return;
        }

        // The workbook books refunds under the desk: a receipt against an expense desk is
        // money returned, never income.
        if ($row['flow'] === PRFLedgerFlow::RECEIPT && str_starts_with($code, 'expense.desk.')) {
            $code = 'refund.desk.' . substr($code, strlen('expense.desk.'));
        }

        $row['category_code'] = $code;
        $parsed['rows'][] = $row;
    }

    /**
     * The label a row is mapped by: its desk/category, else its description, else its counterparty.
     */
    public static function rowKey(?string $label, ?string $description, ?string $counterparty): string
    {
        foreach ([$label, $description, $counterparty] as $candidate) {
            $normalised = self::normaliseLabel($candidate);

            if ($normalised !== '') {
                return $normalised;
            }
        }

        return '(blank)';
    }

    private function isOpeningBalance(int $rowNumber, ?string $counterparty, ?string $description, ?string $label): bool
    {
        foreach ([$counterparty, $description, $label] as $text) {
            $normalised = self::normaliseLabel($text);

            if (
                str_contains($normalised, 'opening balance')
                || str_starts_with($normalised, 'bal c/f')
                || str_contains($normalised, 'balance b/f')
                || str_contains($normalised, 'balance c/f')
            ) {
                return true;
            }
        }

        // Row 3 holds the opening balance, unless it already looks like a normal entry.
        return (
            $rowNumber === 3
            && self::normaliseLabel($counterparty) === ''
            && self::normaliseLabel($description) === ''
        );
    }

    /**
     * The treasurer's mapping wins; `new:{label}` means "create the category they described".
     * With $configured, fall back to the built-in workbook map in config/prf/finance.php.
     *
     * @param  array<string, string|array<string, mixed>>  $mapping
     */
    private function lookupCode(string $normalised, array $mapping, bool $configured = true): ?string
    {
        if ($normalised === '') {
            return null;
        }

        if (isset($mapping[$normalised])) {
            return is_array($mapping[$normalised]) ? 'new:' . $normalised : (string) $mapping[$normalised];
        }

        if (!$configured) {
            return null;
        }

        $map = (array) config('prf.finance.import.category_map', []);

        return isset($map[$normalised]) && is_string($map[$normalised]) ? $map[$normalised] : null;
    }

    /**
     * @param  array<string, array{label: string, count: int, sheets: list<string>, example: string|null}>  $unmapped
     * @param  array<string, mixed>  $row
     */
    private function trackUnmapped(array &$unmapped, array $row): void
    {
        /** @var string $normalised */
        $normalised = (string) $row['normalised'];

        $unmapped[$normalised] ??= [
            'label' => $row['label'] ?? $row['description'] ?? $row['counterparty'] ?? '(blank)',
            'count' => 0,
            'sheets' => [],
            'example' => null,
        ];
        $unmapped[$normalised]['count']++;

        if (!in_array($row['sheet'], $unmapped[$normalised]['sheets'], true)) {
            $unmapped[$normalised]['sheets'][] = $row['sheet'];
        }

        $unmapped[$normalised]['example'] ??= is_string($row['description']) ? $row['description'] : null;
    }

    /**
     * Pair each transfer row with its opposite-sign row on another sheet: same amount, ±3 days.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{paired: list<array<string, mixed>>, unpaired: list<array<string, mixed>>}
     */
    private function pairTransfers(array $rows): array
    {
        $legs = array_values(array_filter($rows, fn(array $row): bool => $row['kind'] === 'transfer'));

        usort($legs, fn(array $a, array $b): int => $a['date']->timestamp <=> $b['date']->timestamp);

        $paired = [];
        $used = [];

        // Labelled transfers pair with each other first, then with unlabelled M-Shwari movements.
        foreach ([false, true] as $allowUnlabelled) {
            foreach ($legs as $outIndex => $out) {
                if (isset($used[$outIndex]) || $out['flow'] !== PRFLedgerFlow::PAYMENT) {
                    continue;
                }

                $best = null;
                $bestDistance = PHP_INT_MAX;

                foreach ($legs as $inIndex => $in) {
                    $unlabelled = (int) ($out['needs_choice'] ?? false) + (int) ($in['needs_choice'] ?? false);

                    if (
                        isset($used[$inIndex])
                        || $in['flow'] !== PRFLedgerFlow::RECEIPT
                        || $in['sheet'] === $out['sheet']
                        || $unlabelled > (int) $allowUnlabelled
                    ) {
                        continue;
                    }

                    if ((int) $in['amount'] !== (int) $out['amount']) {
                        continue;
                    }

                    $distance = abs($in['date']->diffInDays($out['date'], absolute: true));

                    if ($distance <= 3 && $distance < $bestDistance) {
                        $best = $inIndex;
                        $bestDistance = $distance;
                    }
                }

                if ($best === null) {
                    continue;
                }

                $used[$outIndex] = true;
                $used[$best] = true;

                $in = $legs[$best];
                $paired[] = [
                    'from_sheet' => $out['sheet'],
                    'to_sheet' => $in['sheet'],
                    'amount' => (int) $out['amount'],
                    'transferred_on' => $out['date']->toDateString(),
                    'reference' => $out['reference'] ?? $in['reference'],
                    'description' => $out['description'] ?? $in['description'],
                    'out' => $out,
                    'in' => $in,
                ];
            }
        }

        $unpaired = [];

        foreach ($legs as $index => $leg) {
            if (isset($used[$index])) {
                continue;
            }

            $unpaired[] = [
                'sheet' => $leg['sheet'],
                'row' => $leg['row'],
                'date' => $leg['date']->toDateString(),
                'amount' => $leg['amount'],
                'flow' => $leg['flow']->getLabel(),
                'description' => $leg['description'],
            ];
        }

        return ['paired' => $paired, 'unpaired' => $unpaired];
    }

    /**
     * Rows whose label doesn't resolve to a chart category — plus every transfer row when the
     * transfer category itself is missing — can't be posted, so they join the unmapped list.
     *
     * @param  array{rows: list<array<string, mixed>>, sheets: array<string, array{type: PRFFinancialAccountType}>, skipped: list<array{sheet: string, row: int, reason: string, dated?: bool}>, unmapped: array<string, array{label: string, count: int, sheets: list<string>, example: string|null}>}  $parsed
     * @param  array<string, int>  $codeToCategoryId
     */
    private function demoteRowsWithMissingCategories(array &$parsed, array $codeToCategoryId): void
    {
        $transferMissing = LedgerCategory::query()->where('code', 'transfer')->first() === null;

        foreach ($parsed['rows'] as $index => $row) {
            if ($row['kind'] === 'transfer') {
                if ($transferMissing) {
                    $parsed['rows'][$index]['kind'] = 'unmapped';
                    $parsed['rows'][$index]['category_code'] = null;
                    $this->trackUnmapped($parsed['unmapped'], $row);
                }

                continue;
            }

            if (
                in_array($row['kind'], ['mapped', 'opening'], true)
                && !isset($codeToCategoryId[(string) $row['category_code']])
            ) {
                $parsed['rows'][$index]['kind'] = 'unmapped';
                $parsed['rows'][$index]['category_code'] = null;
                $this->trackUnmapped($parsed['unmapped'], $row);
            }
        }
    }

    /**
     * @return array{date: int, counterparty: int|null, description: int|null, reference: int|null, receipts: int, payments: int, desk: int|null}
     */
    private function detectColumns(Worksheet $sheet): array
    {
        $maxCol = Coordinate::columnIndexFromString($sheet->getHighestColumn());
        $headers = [];

        for ($col = 1; $col <= $maxCol; $col++) {
            $headers[$col] = self::normaliseLabel($this->cellText($sheet, $col, 2));
        }

        $columns = [
            'date' => 1,
            'counterparty' => 2,
            'description' => 3,
            'reference' => 4,
            'receipts' => 5,
            'payments' => 6,
            'desk' => 9,
        ];
        $found = [
            'date' => false,
            'counterparty' => false,
            'description' => false,
            'reference' => false,
            'receipts' => false,
            'payments' => false,
            'desk' => false,
        ];

        foreach ($headers as $col => $header) {
            if ($header === '') {
                continue;
            }

            if (!$found['desk'] && (str_contains($header, 'desk') || $header === 'category' || $header === 'vote')) {
                $columns['desk'] = $col;
                $found['desk'] = true;
            } elseif (!$found['date'] && str_contains($header, 'date')) {
                $columns['date'] = $col;
                $found['date'] = true;
            } elseif (
                !$found['counterparty']
                && (
                    str_contains($header, 'payment to')
                    || str_contains($header, 'receipt from')
                    || str_contains($header, 'received from')
                    || str_contains($header, 'paid to')
                    || str_contains($header, 'to/from')
                    || str_contains($header, 'payee')
                    || $header === 'payer'
                )
            ) {
                $columns['counterparty'] = $col;
                $found['counterparty'] = true;
            } elseif (
                !$found['description']
                && (
                    str_contains($header, 'description')
                    || str_contains($header, 'detail')
                    || str_contains($header, 'narration')
                    || str_contains($header, 'particular')
                )
            ) {
                $columns['description'] = $col;
                $found['description'] = true;
            } elseif (
                !$found['reference']
                && (
                    str_contains($header, 'reference')
                    || str_contains($header, 'receipt no')
                    || str_contains($header, 'receipt number')
                    || str_contains($header, 'voucher')
                    || str_contains($header, 'cheque')
                    || $header === 'ref'
                )
            ) {
                $columns['reference'] = $col;
                $found['reference'] = true;
            } elseif (
                !$found['payments']
                && (
                    str_contains($header, 'payment')
                    || str_contains($header, 'charge')
                    || str_contains($header, 'withdraw')
                    || str_contains($header, 'expense')
                    || str_contains($header, 'paid')
                    || str_contains($header, ' out')
                )
            ) {
                $columns['payments'] = $col;
                $found['payments'] = true;
            } elseif (
                !$found['receipts']
                && (
                    str_contains($header, 'receipt')
                    || str_contains($header, 'deposit')
                    || str_contains($header, 'debit')
                    || str_contains($header, 'credit')
                    || str_contains($header, 'received')
                    || str_contains($header, ' in')
                )
            ) {
                $columns['receipts'] = $col;
                $found['receipts'] = true;
            }
        }

        // Text columns that aren't in this sheet stay empty rather than reading an amount column.
        foreach (['desk', 'reference', 'counterparty', 'description'] as $optional) {
            if (!$found[$optional]) {
                $columns[$optional] = null;
            }
        }

        return $columns;
    }

    private function cellValue(Worksheet $sheet, ?int $column, int $row): mixed
    {
        if ($column === null) {
            return null;
        }

        $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . $row);

        if (!$cell->isFormula()) {
            $value = $cell->getValue();

            return $value instanceof RichText ? $value->getPlainText() : $value;
        }

        // Only the account sheets are loaded, so a reference to any other sheet can't be worked
        // out here: take the value the spreadsheet saved.
        $cached = $cell->getOldCalculatedValue();

        if ($cached !== null && str_contains((string) $cell->getValue(), '!')) {
            return $cached;
        }

        try {
            $value = $cell->getCalculatedValue();
        } catch (Throwable) {
            return $cached ?? '#ERROR';
        }

        return is_string($value) && str_starts_with($value, '#') ? $cached ?? $value : $value;
    }

    private function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : 'date';
    }

    /**
     * Something is written where the amount goes, but it isn't a number.
     */
    private function isUnreadableAmount(mixed $value): bool
    {
        if (!is_string($value) || in_array(trim($value), ['', '-', '—'], true)) {
            return false;
        }

        $cleaned = $this->cleanAmount($value);

        return $cleaned !== '-' && !is_numeric($cleaned);
    }

    private function cleanAmount(string $value): string
    {
        return str_ireplace(['kes', 'ksh', '/=', ',', ' '], '', trim($value));
    }

    private function cellText(Worksheet $sheet, ?int $column, int $row): ?string
    {
        $value = $this->cellValue($sheet, $column, $row);

        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return null;
        }

        if (is_bool($value)) {
            return null;
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            $value = (string) $value;
        }

        if (!is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function parseAmount(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return null;
        }

        if (is_bool($value)) {
            return null;
        }

        if (is_numeric($value)) {
            $amount = (int) round((float) $value);

            return $amount === 0 ? null : $amount;
        }

        $cleaned = $this->cleanAmount((string) $value);

        if (!is_numeric($cleaned)) {
            return null;
        }

        $amount = (int) round((float) $cleaned);

        return $amount === 0 ? null : $amount;
    }

    private function parseDate(mixed $value, Worksheet $sheet, ?int $column, int $row): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->startOfDay();
        }

        if (is_numeric($value)) {
            $serial = (float) $value;

            if ($serial > 20000 && $serial < 80000) {
                try {
                    return Carbon::instance(Date::excelToDateTimeObject($serial))->startOfDay();
                } catch (Throwable) {
                    return null;
                }
            }

            if ($column !== null) {
                try {
                    $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . $row);

                    if (Date::isDateTime($cell)) {
                        return Carbon::instance(Date::excelToDateTimeObject($serial))->startOfDay();
                    }
                } catch (Throwable) {
                    return null;
                }
            }

            return null;
        }

        $text = trim((string) $value);

        foreach (['d/m/Y', 'd-m-Y', 'd.m.Y', 'j M Y', 'd M Y', 'j M y', 'd M y', 'Y-m-d'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, $text);
                $issues = date_parse_from_format($format, $text);

                // "31/04" would otherwise roll over into May.
                return $issues['warning_count'] > 0 ? null : $date->startOfDay();
            } catch (Throwable) {
                continue;
            }
        }

        // Checked the same way, so "2026/04/31" is unreadable rather than 1 May.
        if (date_parse($text)['warning_count'] > 0) {
            return null;
        }

        try {
            return Carbon::parse($text)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private function defaultAccountNames(): array
    {
        $names = [];

        foreach ((array) config('prf.finance.accounts', []) as $account) {
            $type = $account['type'] ?? null;
            $value = $type instanceof PRFFinancialAccountType ? $type->value : (int) $type;
            $names[$value] = (string) ($account['name'] ?? '');
        }

        return $names;
    }

    /**
     * @param  list<string>  $created
     */
    private function ensureAccount(PRFFinancialAccountType $type, string $sheetName, array &$created): FinancialAccount
    {
        $account = FinancialAccount::query()->active()->where('type', $type)->orderBy('id')->first();

        if ($account instanceof FinancialAccount) {
            return $account;
        }

        $names = $this->defaultAccountNames();

        $account = CreateAccountJob::dispatchSync([
            'name' => $names[$type->value] ?? $sheetName,
            'type' => $type->value,
            'is_active' => true,
        ]);

        $created[] = $account->name;

        return $account;
    }

    /**
     * Resolve every category code used by the rows to an id. `new:{label}` codes create the
     * category the treasurer described in the preview, so their choices become real categories
     * before any line is posted. One workbook label can land in several categories (a desk's
     * payments are expenses, its receipts are refunds), so rows resolve by code, not by label.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string|array<string, mixed>>  $mapping
     * @return array{0: array<string, int>, 1: list<string>}
     */
    private function resolveCategories(array $rows, array $mapping): array
    {
        $byCode = [];
        $created = [];

        foreach ($rows as $row) {
            $code = $row['category_code'];

            if (!in_array($row['kind'], ['mapped', 'opening'], true) || !is_string($code) || isset($byCode[$code])) {
                continue;
            }

            if (str_starts_with($code, 'new:')) {
                $label = substr($code, strlen('new:'));
                $spec = $mapping[$label] ?? null;

                if (is_array($spec)) {
                    $byCode[$code] = $this->ensureMappedCategory($label, $spec, $created)->id;
                }

                continue;
            }

            $category = $this->findCategory($code);

            if ($category instanceof LedgerCategory) {
                $byCode[$code] = $category->id;
            }
        }

        return [$byCode, $created];
    }

    /**
     * Find a category by code, or by `ulid:{ulid}` for custom categories created inline.
     */
    private function findCategory(string $code): ?LedgerCategory
    {
        if (str_starts_with($code, 'ulid:')) {
            return LedgerCategory::query()
                ->where('ulid', substr($code, strlen('ulid:')))
                ->first();
        }

        return LedgerCategory::query()->where('code', $code)->first();
    }

    /**
     * @param  array{name?: string, kind?: int|string, responsible_desk?: int|null}  $spec
     * @param  list<string>  $created
     */
    private function ensureMappedCategory(string $normalised, array $spec, array &$created): LedgerCategory
    {
        $name = trim((string) ($spec['name'] ?? ''));

        if ($name === '') {
            $name = ucwords($normalised);
        }

        $existing = LedgerCategory::query()->where('name', $name)->first();

        if ($existing instanceof LedgerCategory) {
            return $existing;
        }

        $kind = $spec['kind'] ?? null;
        $kindValue = $kind instanceof \BackedEnum ? $kind->value : (int) $kind;

        $category = CreateCategoryJob::dispatchSync(array_filter(
            [
                'name' => $name,
                'kind' => $kindValue,
                'responsible_desk' => isset($spec['responsible_desk']) ? (int) $spec['responsible_desk'] : null,
                'is_active' => true,
            ],
            fn(mixed $value): bool => $value !== null,
        ));

        $created[] = $category->name;

        return $category;
    }

    /**
     * What makes a movement unique in the workbook, independent of its row number, so inserting a
     * row in the sheet doesn't change the keys of the rows below it.
     *
     * @param  array<string, mixed>  $row
     */
    private function identity(array $row): string
    {
        return implode('|', [
            $row['sheet'],
            $row['date']->toDateString(),
            $row['flow']->value,
            $row['amount'],
            self::normaliseLabel($row['counterparty']),
            self::normaliseLabel($row['description']),
        ]);
    }

    /**
     * The key rows were posted under before they were remembered by row.
     *
     * @param  array<string, mixed>  $row
     */
    private function contentKey(array $row): string
    {
        return 'import:' . sha1($this->identity($row) . '|' . ($row['occurrence'] ?? 1));
    }

    /**
     * Where a row sits in the workbook: year, sheet, row number and which amount column.
     *
     * @param  array<string, mixed>  $row
     */
    private function rowReference(int $year, array $row): string
    {
        return implode('|', [$year, self::normaliseLabel($row['sheet']), $row['row'], $row['slot']]);
    }

    /**
     * What a row said when it was posted: date, direction, amount and wording. A `|` or a backslash
     * in the wording is escaped, so fields can't run into each other; other wording hashes as before.
     * `$escaped: false` gives what lines posted before the escaping carry.
     *
     * @param  array<string, mixed>  $row
     */
    private function fingerprint(array $row, bool $escaped = true): string
    {
        return implode('|', [
            $row['date']->toDateString(),
            $row['flow']->value,
            $row['amount'],
            sha1(implode('|', array_map(function (mixed $field) use ($escaped): string {
                $text = self::normaliseLabel(is_string($field) ? $field : null);

                return $escaped ? str_replace(['\\', '|'], ['\\\\', '\\|'], $text) : $text;
            }, [$row['counterparty'], $row['description'], $row['reference']]))),
        ]);
    }

    /**
     * A new line's source key. Rows move between imports, so one already in use gets a suffix.
     *
     * @param  array<string, mixed>  $row
     */
    private function sourceKey(int $year, array $row): string
    {
        $base = 'import:' . sha1($this->rowReference($year, $row) . '|' . $this->fingerprint($row));
        $key = $base;

        for ($next = 2; LedgerEntry::withTrashed()->where('source_key', $key)->exists(); $next++) {
            $key = "{$base}:{$next}";
        }

        return $key;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function lineAttributes(LedgerImport $import, FinancialAccount $account, array $row): array
    {
        return [
            'financial_account_id' => $account->id,
            'flow' => $row['flow'],
            'channel' => PRFLedgerChannel::defaultFor($account->type),
            'amount' => $row['amount'],
            'transacted_on' => $row['date']->toDateString(),
            'counterparty' => $row['counterparty'],
            'description' => $row['description'],
            'reference' => $row['reference'],
            'ledger_import_id' => $import->id,
            'recorded_by' => $import->imported_by,
            'source_key' => $this->sourceKey($import->year, $row),
            'import_row_key' => $this->rowReference($import->year, $row),
            'import_fingerprint' => $this->fingerprint($row),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function postTransferLine(LedgerImport $import, FinancialAccount $account, array $row): void
    {
        $this->ledger->post([
            ...$this->lineAttributes($import, $account, $row),
            'ledger_category_id' => $this->chart->transfer()->id,
        ]);
    }

    /**
     * A paired transfer becomes one AccountTransfer via its job, so both balances move and the
     * lines keep the job's transfer:{id} source keys.
     *
     * @param  array<string, FinancialAccount>  $accounts
     * @param  array<string, mixed>  $pair
     */
    private function postTransferPair(LedgerImport $import, array $accounts, array $pair): void
    {
        $from = $accounts[$pair['from_sheet']];
        $to = $accounts[$pair['to_sheet']];

        $transfer = CreateTransferJob::dispatchSync([
            'from_financial_account_ulid' => $from->ulid,
            'to_financial_account_ulid' => $to->ulid,
            'amount' => $pair['amount'],
            'transferred_on' => $pair['transferred_on'],
            'reference' => $pair['reference'],
            'description' => $pair['description'] ?? "Transfer from {$from->name} to {$to->name}",
            'recorded_by' => $import->imported_by,
        ]);

        /** Link the transfer's lines to their rows without touching their source keys. */
        $transfer
            ->ledgerEntries()
            ->get()
            ->each(function (LedgerEntry $entry) use ($import, $pair): void {
                $leg = $entry->flow === PRFLedgerFlow::PAYMENT ? $pair['out'] : $pair['in'];

                $entry->updateQuietly([
                    'ledger_import_id' => $import->id,
                    'recorded_by' => $import->imported_by,
                    'import_row_key' => $this->rowReference($import->year, $leg),
                    'import_fingerprint' => $this->fingerprint($leg),
                ]);
            });
    }
}
