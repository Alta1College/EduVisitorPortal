<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources;

/** A house group (class) at a campus. The teacher e-mail is only used to match a portal user. */
final readonly class GroupRecord
{
    public function __construct(
        public string $groupCode,
        public string $campusCode,
        public string $groupName,
        public ?string $teacherEmail,
    ) {}
}
