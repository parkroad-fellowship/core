<?php

use App\Filament\Widgets\RequisitionsAwaitingDisbursementWidget;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    actingAsTenantUser();

    $this->requisition = approvedRequisition();
    $this->requisition->update(['paid_outside_ledger_at' => now()]);
});

it('lists requisitions marked as paid before the cashbook only when asked', function () {
    Livewire::test(RequisitionsAwaitingDisbursementWidget::class)
        ->assertCanNotSeeTableRecords([$this->requisition])
        ->filterTable('show', 'paid_before_cashbook')
        ->assertCanSeeTableRecords([$this->requisition]);
});

it('undoes a paid before the cashbook mark from the widget', function () {
    Livewire::test(RequisitionsAwaitingDisbursementWidget::class)
        ->filterTable('show', 'paid_before_cashbook')
        ->assertActionHidden(TestAction::make('record_disbursement')->table($this->requisition))
        ->callAction(TestAction::make('not_paid_yet')->table($this->requisition));

    expect($this->requisition->fresh())->paid_outside_ledger_at->toBeNull()->payout_confirmed_due_at->not->toBeNull();
});
