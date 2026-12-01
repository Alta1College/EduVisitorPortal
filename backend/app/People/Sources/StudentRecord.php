<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources;

/** A current student, as delivered by the student source. */
final readonly class StudentRecord
{
    public function __construct(
        public string $studentId,
        public string $firstName,
        public ?string $lastName,
        public ?string $yearLevel,
        public string $campusCode,
        public ?string $groupCode,
    ) {}
}
