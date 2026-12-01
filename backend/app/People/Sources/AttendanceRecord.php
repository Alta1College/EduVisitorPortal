<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources;

use Carbon\CarbonImmutable;

/** One roll mark for a student (status present, late or absent). */
final readonly class AttendanceRecord
{
    public function __construct(
        public string $studentId,
        public string $session,
        public string $status,
        public CarbonImmutable $markedAt,
    ) {}
}
