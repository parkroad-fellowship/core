<?php

namespace App\Notifications\Concerns;

use App\Models\AccountingEvent;
use App\Models\Mission;
use App\Models\PRFEvent;
use App\Models\Requisition;

/**
 * The app opens a requisition through its activity, so those ulids travel with it.
 */
trait BuildsFinanceTargets
{
    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    protected function requisitionTarget(Requisition $requisition): array
    {
        $ulids = ['requisition' => $requisition->ulid];
        $accountingEvent = $requisition->accountingEvent;

        if ($accountingEvent) {
            $ulids['accounting_event'] = $accountingEvent->ulid;

            $source = $accountingEvent->accountingEventable;

            if ($source instanceof Mission) {
                $ulids['mission'] = $source->ulid;
            } elseif ($source instanceof PRFEvent) {
                $ulids['activity'] = $source->ulid;
            }
        }

        return ['kind' => 'requisition', 'ulids' => $ulids];
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    protected function accountingEventTarget(AccountingEvent $accountingEvent): array
    {
        $source = $accountingEvent->accountingEventable;
        $kind = match (true) {
            $source instanceof Mission => 'mission',
            $source instanceof PRFEvent => 'activity',
            default => 'accounting_event',
        };

        return [
            'kind' => $kind,
            'ulids' => [$kind => $kind === 'accounting_event' ? $accountingEvent->ulid : $source->ulid],
        ];
    }
}
