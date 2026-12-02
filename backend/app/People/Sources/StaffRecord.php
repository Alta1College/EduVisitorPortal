<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources;

/** A current staff member. The mobile is as delivered (normalised by the sync). */
final readonly class StaffRecord
{
    public function __construct(
        public string $staffId,
        public string $firstName,
        public ?string $lastName,
        public ?string $mobile,
    ) {}
}
