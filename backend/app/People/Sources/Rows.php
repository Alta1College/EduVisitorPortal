<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Turns one row of the documented columns (docs/fork/sis-workforce-roll-call.md) into a record,
 * or null when it is incomplete or invalid. Shared by every driver, so CSV files and SQL views
 * are validated the same way. Values arrive as trimmed strings; only the listed columns are read.
 */
final class Rows
{
    private const ATTENDANCE_STATUSES = ['present', 'late', 'absent'];

    /**
     * @param  array<string, string>  $row
     */
    public static function student(array $row): ?StudentRecord
    {
        $firstName = ($row['preferred_name'] ?? '') !== '' ? $row['preferred_name'] : ($row['first_name'] ?? '');

        if (! self::required($row['student_id'] ?? '', 64) || ! self::required($firstName, 191) || ! self::required($row['campus_code'] ?? '', 64)
            || ! self::optional($row['last_name'] ?? '', 191) || ! self::optional($row['year_level'] ?? '', 20) || ! self::optional($row['group_code'] ?? '', 64)) {
            return null;
        }

        return new StudentRecord(
            $row['student_id'],
            $firstName,
            self::nullable($row['last_name'] ?? ''),
            self::nullable($row['year_level'] ?? ''),
            $row['campus_code'],
            self::nullable($row['group_code'] ?? ''),
        );
    }

    /**
     * @param  array<string, string>  $row
     */
    public static function group(array $row): ?GroupRecord
    {
        if (! self::required($row['group_code'] ?? '', 64) || ! self::required($row['campus_code'] ?? '', 64) || ! self::required($row['group_name'] ?? '', 191)) {
            return null;
        }

        $email = $row['teacher_email'] ?? '';

        return new GroupRecord(
            $row['group_code'],
            $row['campus_code'],
            $row['group_name'],
            filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null,
        );
    }

    /**
     * @param  array<string, string>  $row
     */
    public static function attendance(array $row, string $timezone): ?AttendanceRecord
    {
        $status = strtolower($row['status'] ?? '');
        $markedAt = self::time($row['marked_at'] ?? '', $timezone);

        if (! self::required($row['student_id'] ?? '', 64) || ! self::required($row['session'] ?? '', 10)
            || ! in_array($status, self::ATTENDANCE_STATUSES, true) || $markedAt === null) {
            return null;
        }

        return new AttendanceRecord($row['student_id'], strtoupper($row['session']), $status, $markedAt);
    }

    /**
     * @param  array<string, string>  $row
     */
    public static function staff(array $row): ?StaffRecord
    {
        if (! self::required($row['staff_id'] ?? '', 64) || ! self::required($row['first_name'] ?? '', 191)
            || ! self::optional($row['last_name'] ?? '', 191) || ! self::optional($row['mobile'] ?? '', 40)) {
            return null;
        }

        return new StaffRecord($row['staff_id'], $row['first_name'], self::nullable($row['last_name'] ?? ''), self::nullable($row['mobile'] ?? ''));
    }

    /**
     * @param  array<string, string>  $row
     */
    public static function shift(array $row, string $timezone): ?StaffShiftRecord
    {
        $kind = strtolower($row['kind'] ?? '');
        $startsAt = self::time($row['starts_at'] ?? '', $timezone);
        $endsAt = self::time($row['ends_at'] ?? '', $timezone);

        if (! self::required($row['staff_id'] ?? '', 64) || ! self::required($row['location_id'] ?? '', 64)
            || ! in_array($kind, [StaffShiftRecord::ROSTERED, StaffShiftRecord::RELIEF], true)
            || $startsAt === null || (($row['ends_at'] ?? '') !== '' && $endsAt === null)) {
            return null;
        }

        return new StaffShiftRecord($row['staff_id'], $row['location_id'], $kind, $startsAt, $endsAt);
    }

    /**
     * A date/time; without an offset it is read in the given timezone. Null when unreadable.
     */
    public static function time(string $value, string $timezone): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, $timezone);
        } catch (Throwable) {
            return null;
        }
    }

    private static function required(string $value, int $max): bool
    {
        return $value !== '' && mb_strlen($value) <= $max;
    }

    private static function optional(string $value, int $max): bool
    {
        return mb_strlen($value) <= $max;
    }

    private static function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
