<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Emergency\Broadcast;

/**
 * What one run of EmergencyBroadcast::send() left for the job to do.
 */
enum BroadcastRun
{
    /** Nothing left to send now. */
    case Done;

    /** Some texts hit a temporary problem (provider unreachable, 429, 5xx) and are still pending. */
    case Retry;

    /** Another worker holds this roll call's send lock: nothing was sent, try again shortly. */
    case Busy;
}
