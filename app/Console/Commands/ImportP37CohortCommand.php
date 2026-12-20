<?php

namespace App\Console\Commands;

use App\Services\CustomerTaggingService;
use App\Services\P37CohortImportService;
use Illuminate\Console\Command;

class ImportP37CohortCommand extends Command
{
    protected $signature = 'cohort:import-p37 {file : Path of the CSV (num_table,prenoms,nom,telephone,filiere,region_bac,ville_bac)}';

    protected $description = 'Import the UGB P37 student list and tag the existing customers who are in it (safe to re-run)';

    public function handle(P37CohortImportService $p37CohortImportService, CustomerTaggingService $customerTaggingService): int
    {
        $filePath = $this->argument('file');

        if (! is_readable($filePath)) {
            $this->error("Cannot read {$filePath}");

            return self::FAILURE;
        }

        $this->info($p37CohortImportService->importFromCsv($filePath).' students in the cohort list.');
        $this->info($customerTaggingService->attachP37TagToExistingCustomers().' existing customers newly tagged P37.');

        return self::SUCCESS;
    }
}
