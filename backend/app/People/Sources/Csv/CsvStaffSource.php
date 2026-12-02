<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources\Csv;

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
        $this->skipped = 0;
        $records = [];

        foreach ($this->files->rows('staff.csv', ['staff_id', 'first_name', 'last_name', 'mobile']) as $row) {
            if (! $this->valid($row['staff_id'], 64) || ! $this->valid($row['first_name'], 191) || mb_strlen($row['last_name']) > 191 || mb_strlen($row['mobile']) > 40) {
                $this->skipped++;

                continue;
            }

            $records[] = new StaffRecord($row['staff_id'], $row['first_name'], CsvFile::nullable($row['last_name']), CsvFile::nullable($row['mobile']));
        }

        return $records;
    }

    /**
     * @return list<StaffShiftRecord>
     */
    public function today(): array
    {
        $this->skipped = 0;
        $records = [];
        $kinds = [StaffShiftRecord::ROSTERED, StaffShiftRecord::RELIEF];

        foreach ($this->files->rows('staff_today.csv', ['staff_id', 'location_id', 'kind', 'starts_at', 'ends_at']) as $row) {
            $kind = strtolower($row['kind']);
            $startsAt = CsvFile::time($row['starts_at']);
            $endsAt = CsvFile::time($row['ends_at']);

            if (! $this->valid($row['staff_id'], 64) || ! $this->valid($row['location_id'], 64) || ! in_array($kind, $kinds, true)
                || $startsAt === null || ($row['ends_at'] !== '' && $endsAt === null)) {
                $this->skipped++;

                continue;
            }

            $records[] = new StaffShiftRecord($row['staff_id'], $row['location_id'], $kind, $startsAt, $endsAt);
        }

        return $records;
    }

    private function valid(string $value, int $max): bool
    {
        return $value !== '' && mb_strlen($value) <= $max;
    }
}
