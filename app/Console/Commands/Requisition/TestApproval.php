<?php

namespace App\Console\Commands\Requisition;

use App\Console\Concerns\RunsForOneTenant;
use App\Jobs\Requisition\ApproveJob;
use App\Jobs\Requisition\RejectJob;
use App\Models\Member;
use App\Models\Requisition;
use Illuminate\Console\Command;

class TestApproval extends Command
{
    use RunsForOneTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:requisitions:test-approval {--tenant= : The id of the tenant to run for}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return $this->forTenantOption(fn(): int => $this->runForTenant());
    }

    private function runForTenant(): int
    {
        $r = Requisition::query()->has('paymentInstruction')->has('requisitionItems')->firstOrFail();

        ApproveJob::dispatchSync($r->ulid, [
            'approved_by_ulid' => Member::query()->firstOrFail()->ulid,
        ]);

        RejectJob::dispatchSync($r->ulid, [
            'approved_by_ulid' => Member::query()->firstOrFail()->ulid,
            'approval_notes' => 'Cool beans',
        ]);

        return self::SUCCESS;
    }
}
