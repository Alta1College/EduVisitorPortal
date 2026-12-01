<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources\Csv;

use App\People\Sources\Rows;
use App\People\Sources\StaffRecord;
use App\People\Sources\StaffShiftRecord;
use App\People\Sources\StaffSource;

/**
 * Staff from CSV exports (docs/fork/sis-workforce-roll-call.md): staff.csv and staff_today.csv.
 * staff_today.csv must already leave out people on leave.
 */
final class CsvStaffSource implements StaffSource
{
    private int $skipped = 0;

    public function __construct(private readonly CsvFile $files) {}

    public function driver(): string
    {
        return 'csv';
    }

    public function skipped(): int
    {
        return $this->skipped;
    }

    /**
     * @return list<StaffRecord>
     */
    public function staff(): array
    {
        return $this->read('staff.csv', ['staff_id', 'first_name', 'last_name', 'mobile'], Rows::staff(...));
    }

    /**
     * @return list<StaffShiftRecord>
     */
    public function today(): array
    {
        $timezone = (string) config('app.timezone');

        return $this->read('staff_today.csv', ['staff_id', 'location_id', 'kind', 'starts_at', 'ends_at'], fn (array $row) => Rows::shift($row, $timezone));
    }

    /**
     * @template T
     *
     * @param  list<string>  $columns
     * @param  callable(array<string, string>): (T|null)  $make
     * @return list<T>
     */
    private function read(string $file, array $columns, callable $make): array
    {
        $this->skipped = 0;
        $records = [];

        foreach ($this->files->rows($file, $columns) as $row) {
            $record = $make($row);

            if ($record === null) {
                $this->skipped++;

                continue;
            }

            $records[] = $record;
        }

        return $records;
    }
}
