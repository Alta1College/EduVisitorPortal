<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources\Csv;

use App\People\Sources\AttendanceRecord;
use App\People\Sources\GroupRecord;
use App\People\Sources\StudentRecord;
use App\People\Sources\StudentSource;

/**
 * Students from CSV exports with the same columns as the SIS views
 * (docs/fork/sis-workforce-roll-call.md): students.csv, groups.csv, attendance_today.csv.
 */
final class CsvStudentSource implements StudentSource
{
    private const STATUSES = ['present', 'late', 'absent'];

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
        $this->skipped = 0;
        $records = [];
        $required = ['student_id', 'first_name', 'preferred_name', 'last_name', 'year_level', 'campus_code', 'group_code'];

        foreach ($this->files->rows('students.csv', $required) as $row) {
            $firstName = $row['preferred_name'] !== '' ? $row['preferred_name'] : $row['first_name'];

            if (! $this->valid($row['student_id'], 64) || ! $this->valid($firstName, 191) || ! $this->valid($row['campus_code'], 64)
                || mb_strlen($row['last_name']) > 191 || mb_strlen($row['year_level']) > 20 || mb_strlen($row['group_code']) > 64) {
                $this->skipped++;

                continue;
            }

            $records[] = new StudentRecord(
                $row['student_id'],
                $firstName,
                CsvFile::nullable($row['last_name']),
                CsvFile::nullable($row['year_level']),
                $row['campus_code'],
                CsvFile::nullable($row['group_code']),
            );
        }

        return $records;
    }

    /**
     * @return list<GroupRecord>
     */
    public function groups(): array
    {
        $this->skipped = 0;
        $records = [];

        foreach ($this->files->rows('groups.csv', ['group_code', 'campus_code', 'group_name', 'teacher_email']) as $row) {
            if (! $this->valid($row['group_code'], 64) || ! $this->valid($row['campus_code'], 64) || ! $this->valid($row['group_name'], 191)) {
                $this->skipped++;

                continue;
            }

            $email = filter_var($row['teacher_email'], FILTER_VALIDATE_EMAIL) !== false ? $row['teacher_email'] : null;
            $records[] = new GroupRecord($row['group_code'], $row['campus_code'], $row['group_name'], $email);
        }

        return $records;
    }

    /**
     * @return list<AttendanceRecord>
     */
    public function attendance(): array
    {
        $this->skipped = 0;
        $records = [];

        foreach ($this->files->rows('attendance_today.csv', ['student_id', 'session', 'status', 'marked_at']) as $row) {
            $status = strtolower($row['status']);
            $markedAt = CsvFile::time($row['marked_at']);

            if (! $this->valid($row['student_id'], 64) || ! $this->valid($row['session'], 10) || ! in_array($status, self::STATUSES, true) || $markedAt === null) {
                $this->skipped++;

                continue;
            }

            $records[] = new AttendanceRecord($row['student_id'], strtoupper($row['session']), $status, $markedAt);
        }

        return $records;
    }

    private function valid(string $value, int $max): bool
    {
        return $value !== '' && mb_strlen($value) <= $max;
    }
}
