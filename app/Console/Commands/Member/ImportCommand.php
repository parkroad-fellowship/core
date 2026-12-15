<?php

namespace App\Console\Commands\Member;

use App\Console\Concerns\RunsForOneTenant;
use App\Imports\Member\UploadImport;
use Exception;
use Illuminate\Console\Command;
use Maatwebsite\Excel\Facades\Excel;

class ImportCommand extends Command
{
    use RunsForOneTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:members:import {file : Path to the Excel file to import} {--tenant= : The id of the tenant to run for}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import members from an excel sheet document';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return $this->forTenantOption(fn(): int => $this->runForTenant());
    }

    private function runForTenant(): int
    {
        $this->info('Importing members...');

        $filePath = $this->argument('file');

        if (!file_exists($filePath)) {
            $this->error("File not found: {$filePath}");

            return Command::FAILURE;
        }

        try {
            Excel::import(new UploadImport(), $filePath);
            $this->info('Members imported successfully.');

            return Command::SUCCESS;
        } catch (Exception $e) {
            $this->error('Import failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        return self::SUCCESS;
    }
}
