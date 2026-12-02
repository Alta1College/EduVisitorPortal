<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources\Csv;

use App\People\Sources\AttendanceRecord;
use App\People\Sources\GroupRecord;
use App\People\Sources\Rows;
use App\People\Sources\StudentRecord;
use App\People\Sources\StudentSource;

/**
 * Students from CSV exports with the same columns as the SIS views
 * (docs/fork/sis-workforce-roll-call.md): students.csv, groups.csv, attendance_today.csv.
 */
final class CsvStudentSource implements StudentSource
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
     * @return list<StudentRecord>
     */
    public function students(): array
    {
        return $this->read('students.csv', ['student_id', 'first_name', 'preferred_name', 'last_name', 'year_level', 'campus_code', 'group_code'], Rows::student(...));
    }

    /**
     * @return list<GroupRecord>
     */
    public function groups(): array
    {
        return $this->read('groups.csv', ['group_code', 'campus_code', 'group_name', 'teacher_email'], Rows::group(...));
    }

    /**
     * @return list<AttendanceRecord>
     */
    public function attendance(): array
    {
        $timezone = (string) config('app.timezone');

        return $this->read('attendance_today.csv', ['student_id', 'session', 'status', 'marked_at'], fn (array $row) => Rows::attendance($row, $timezone));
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
