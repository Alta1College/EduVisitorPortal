<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources;

use Carbon\CarbonImmutable;

/**
 * A staff member expected at a workforce location today: a roster shift (leave already removed
 * by the source) or a relief clock-in. A relief clock-in has no end until the person clocks out.
 */
final readonly class StaffShiftRecord
{
    public const ROSTERED = 'rostered';

    public const RELIEF = 'relief';

    public function __construct(
        public string $staffId,
        public string $locationCode,
        public string $kind,
        public CarbonImmutable $startsAt,
        public ?CarbonImmutable $endsAt,
    ) {}
}
