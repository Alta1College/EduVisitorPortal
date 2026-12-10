<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Emergency;

use InvalidArgumentException;

/**
 * A change to a roll call that ended meanwhile: another warden ended it, or a real emergency
 * replaced the drill. The pages show a message and point to the open roll call.
 */
class RollCallEnded extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('This roll call has ended.');
    }
}
