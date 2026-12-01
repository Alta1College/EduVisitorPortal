<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources;

/**
 * The school's student information system (drivers: csv; later synergetic_sql).
 * Implementations throw SourceException with a short code when the source cannot be read.
 */
interface StudentSource
{
    public function driver(): string;

    /** Rows the last read ignored because they were incomplete or invalid. */
    public function skipped(): int;

    /**
     * Current, enrolled students.
     *
     * @return iterable<StudentRecord>
     */
    public function students(): iterable;

    /**
     * @return iterable<GroupRecord>
     */
    public function groups(): iterable;

    /**
     * Today's roll marks. Marks from other days may be included; the sync ignores them.
     *
     * @return iterable<AttendanceRecord>
     */
    public function attendance(): iterable;
}
