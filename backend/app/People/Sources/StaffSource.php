<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources;

/**
 * The school's workforce system (drivers: csv; later ready_workforce).
 * Implementations throw SourceException with a short code when the source cannot be read.
 */
interface StaffSource
{
    public function driver(): string;

    /** Rows the last read ignored because they were incomplete or invalid. */
    public function skipped(): int;

    /**
     * Current staff, including relief staff.
     *
     * @return iterable<StaffRecord>
     */
    public function staff(): iterable;

    /**
     * Who is expected on site today: roster shifts minus approved leave, and relief clock-ins.
     * Records from other days may be included; the sync ignores them.
     *
     * @return iterable<StaffShiftRecord>
     */
    public function today(): iterable;
}
