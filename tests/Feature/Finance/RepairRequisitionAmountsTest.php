<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFPaymentMethod;
use App\Helpers\Utils;
use App\Models\ExpenseCategory;
use App\Models\Member;
use App\Models\PaymentInstruction;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Activitylog\Models\Activity;

/**
 * A requisition whose stored amounts are written past the observer and saving hooks, as old records
 * were. An item total of null means no items.
 *
 * @param  array<string, mixed>  $attributes
 */
function staleRequisition(?int $itemTotal, int $total, ?int $paymentAmount = null, array $attributes = []): Requisition
{
    $requisition = Requisition::factory()->create();

    if ($itemTotal !== null) {
        RequisitionItem::query()->create([
            'requisition_id' => $requisition->id,
            'expense_category_id' => ExpenseCategory::factory()->create()->id,
            'item_name' => 'Fuel',
            'unit_price' => $itemTotal,
            'quantity' => 1,
        ]);
    }

    if ($paymentAmount !== null) {
        PaymentInstruction::query()->create([
            'requisition_id' => $requisition->id,
            'payment_method' => PRFPaymentMethod::MPESA->value,
            'recipient_name' => 'Jane',
        ]);
        PaymentInstruction::query()->where('requisition_id', $requisition->id)->update(['amount' => $paymentAmount]);
    }

    Requisition::query()->whereKey($requisition->id)->update(['total_amount' => $total, ...$attributes]);

    return $requisition->fresh();
}

/**
 * @return array{int, int|null}
 */
function storedAmounts(Requisition $requisition): array
{
    $requisition = $requisition->fresh();

    return [$requisition->total_amount, $requisition->paymentInstruction?->amount];
}

function repairAmounts(bool $dryRun = false, bool $rebuildSheets = false): string
{
    $tenant = tenant();

    expect(Artisan::call('prf:requisitions:repair-amounts', [
        '--dry-run' => $dryRun,
        '--rebuild-sheets' => $rebuildSheets,
    ]))
        ->toBe(0);

    // The command ends tenancy after each tenant.
    initTenancy($tenant);

    return Artisan::output();
}

function approvalSheetName(Requisition $requisition): string
{
    return Utils::financeMailPath($requisition, Utils::generateRequisitionFileName(
        requisition: $requisition,
        type: 'approval',
        extension: '.xlsx',
    ));
}

beforeEach(function () {
    Excel::fake();
});

it('lists what would change and changes nothing on a dry run', function () {
    $requisition = staleRequisition(4_050, 3_250, 3_250, ['approval_status' => PRFApprovalStatus::APPROVED]);

    $output = repairAmounts(dryRun: true);

    expect($output)
        ->toContain("{$requisition->ulid}: would set total 3250 -> 4050")
        ->toContain("{$requisition->ulid}: would set payment amount 3250 -> 4050")
        ->toContain("{$requisition->ulid}: would rebuild the approval sheet");
    expect(storedAmounts($requisition))->toBe([3_250, 3_250]);
    expect(fn() => Excel::assertStored(approvalSheetName($requisition)))
        ->toThrow(PHPUnit\Framework\AssertionFailedError::class);
});

it('corrects a total, then the payment amount', function () {
    $both = staleRequisition(4_050, 3_250, 3_000);
    $paymentOnly = staleRequisition(69_760, 69_760, 45_000);

    $output = repairAmounts();

    expect($output)
        ->toContain("{$both->ulid}: set total 3250 -> 4050")
        ->toContain("{$both->ulid}: set payment amount 3000 -> 4050")
        ->toContain("{$paymentOnly->ulid}: set payment amount 45000 -> 69760")
        ->not->toContain("{$paymentOnly->ulid}: set total");
    expect(storedAmounts($both))->toBe([4_050, 4_050]);
    expect(storedAmounts($paymentOnly))->toBe([69_760, 69_760]);

    $logged = fn(Requisition|PaymentInstruction $model) => Activity::query()
        ->where('description', 'Requisition amounts repaired')
        ->whereMorphedTo('subject', $model)
        ->sole()
        ->properties->toArray();

    expect($logged($both))->toEqual(['old' => ['total_amount' => 3_250], 'attributes' => ['total_amount' => 4_050]]);
    expect($logged($paymentOnly->paymentInstruction))->toEqual([
        'old' => ['amount' => 45_000],
        'attributes' => ['amount' => 69_760],
    ]);
});

it('leaves a typed total with no items for the owner to decide', function () {
    $requisition = staleRequisition(null, 5_000, 4_000, ['approval_status' => PRFApprovalStatus::APPROVED]);

    $output = repairAmounts();

    expect($output)
        ->toContain("Needs the owner's decision")
        ->toContain("{$requisition->ulid}: total 5000, payment amount 4000")
        ->not->toContain("{$requisition->ulid}: set");
    expect(storedAmounts($requisition))->toBe([5_000, 4_000]);
    expect(fn() => Excel::assertStored(approvalSheetName($requisition)))
        ->toThrow(PHPUnit\Framework\AssertionFailedError::class);
});

it('leaves a payment amount with no items and a zero total for the owner to decide', function () {
    $requisition = staleRequisition(null, 0, 4_000);

    $output = repairAmounts();

    expect($output)
        ->toContain("{$requisition->ulid}: total 0, payment amount 4000")
        ->not->toContain("{$requisition->ulid}: set");
    expect(storedAmounts($requisition))->toBe([0, 4_000]);
});

it('rebuilds the sheet for approved requisitions without notifying', function () {
    // People who would be told if the job notified.
    $requisition = staleRequisition(4_050, 4_050, 3_250, [
        'approval_status' => PRFApprovalStatus::APPROVED,
        'appointed_approver_id' => Member::factory()->create()->id,
        'approved_by' => Member::factory()->create()->id,
    ]);
    Notification::fake();

    repairAmounts();

    Excel::assertStored(approvalSheetName($requisition));
    Notification::assertNothingSent();
});

it('leaves the sheet of a correct approved requisition alone unless asked to rebuild it', function () {
    $requisition = staleRequisition(4_050, 4_050, 4_050, ['approval_status' => PRFApprovalStatus::APPROVED]);
    Notification::fake();

    expect(repairAmounts())->not->toContain($requisition->ulid);
    expect(fn() => Excel::assertStored(approvalSheetName($requisition)))
        ->toThrow(PHPUnit\Framework\AssertionFailedError::class);

    // Retries a rebuild that failed after an earlier run corrected the amounts.
    expect(repairAmounts(rebuildSheets: true))->toContain("{$requisition->ulid}: rebuilding the approval sheet");
    Excel::assertStored(approvalSheetName($requisition));
    Notification::assertNothingSent();
});
