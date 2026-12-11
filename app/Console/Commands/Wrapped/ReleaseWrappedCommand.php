<?php

namespace App\Console\Commands\Wrapped;

use App\Console\Concerns\RunsForEachTenant;
use App\Jobs\MissionWrapped\CreateJob;
use App\Models\Member;
use App\Models\Tenant;
use App\Services\Wrapped\MemberMissions;
use Illuminate\Console\Command;
use Throwable;

class ReleaseWrappedCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'prf:wrapped:release {--year= : Calendar year to release (defaults to this year)}';

    protected $description = 'Create the Missions Wrapped of every member who served on a mission in the year';

    public function handle(): int
    {
        $option = $this->option('year');
        $year = now()->year;

        if (is_string($option) && $option !== '') {
            if (preg_match('/\A\d{4}\z/', $option) !== 1 || (int) $option < 2000 || (int) $option > $year) {
                $this->error("The --year option must be a four-digit year from 2000 to {$year}.");

                return self::FAILURE;
            }

            $year = (int) $option;
        }

        $withNarrative = config()->boolean('prf.wrapped.release.with_narrative');
        $failedMembers = 0;

        $this->forEachTenant(function (Tenant $tenant) use ($year, $withNarrative, &$failedMembers): void {
            $created = 0;

            MemberMissions::participants($year)
                ->lazyById()
                ->each(function (Member $member) use (
                    $tenant,
                    $year,
                    $withNarrative,
                    &$created,
                    &$failedMembers,
                ): void {
                    // There is no second run, so one member's failure must not cost the others theirs.
                    try {
                        CreateJob::dispatchSync([
                            'member_ulid' => $member->ulid,
                            'year' => $year,
                            'requested_by' => null,
                            'with_narrative' => $withNarrative,
                        ]);

                        $created++;
                    } catch (Throwable $exception) {
                        report($exception);

                        $this->error("Tenant {$tenant->id}, member {$member->ulid}: {$exception->getMessage()}");
                        $failedMembers++;
                    }
                });

            $this->info("Tenant {$tenant->id}: requested {$created} Wrapped(s) for {$year}.");
        });

        return $failedMembers === 0 ? $this->tenantExitCode() : self::FAILURE;
    }
}
