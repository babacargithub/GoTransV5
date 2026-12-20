<?php

namespace App\Services;

use App\Models\P37CohortMember;

/**
 * Loads the UGB P37 student list (CSV: num_table,prenoms,nom,telephone,filiere,region_bac,ville_bac)
 * into p37_cohort_members. Idempotent: students are matched on their 9-digit phone number.
 */
class P37CohortImportService
{
    /**
     * @return int number of distinct students found in the file
     */
    public function importFromCsv(string $filePath): int
    {
        $fileHandle = fopen($filePath, 'r');
        fgetcsv($fileHandle, 0, ',', '"', '');
        $cohortRowsByPhoneNumber = [];

        while (($csvRow = fgetcsv($fileHandle, 0, ',', '"', '')) !== false) {
            $phoneNumber = substr(preg_replace('/\D/', '', (string) ($csvRow[3] ?? '')), -9);

            if (strlen($phoneNumber) !== 9) {
                continue;
            }

            $cohortRowsByPhoneNumber[$phoneNumber] = [
                'phone_number' => $phoneNumber,
                'first_names' => trim($csvRow[1]),
                'last_name' => trim($csvRow[2]),
                'field_of_study' => trim($csvRow[4] ?? '') ?: null,
                'bac_region' => trim($csvRow[5] ?? '') ?: null,
                'bac_city' => trim($csvRow[6] ?? '') ?: null,
            ];
        }

        fclose($fileHandle);

        foreach (array_chunk(array_values($cohortRowsByPhoneNumber), 500) as $cohortRowsChunk) {
            P37CohortMember::upsert(
                $cohortRowsChunk,
                ['phone_number'],
                ['first_names', 'last_name', 'field_of_study', 'bac_region', 'bac_city'],
            );
        }

        return count($cohortRowsByPhoneNumber);
    }
}
