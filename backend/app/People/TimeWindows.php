<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People;

use Carbon\CarbonInterface;

/**
 * Comma-separated HH:MM-HH:MM windows ("08:45-09:45, 13:15-14:15") or "off", in a site's
 * local time. Windows do not cross midnight.
 */
final class TimeWindows
{
    private const TIME = '([01][0-9]|2[0-3]):[0-5][0-9]';

    public static function pattern(): string
    {
        $window = self::TIME.'\s*-\s*'.self::TIME;

        return '/^\s*(off|'.$window.'(\s*,\s*'.$window.')*)\s*$/i';
    }

    public static function contains(?string $spec, CarbonInterface $localNow): bool
    {
        $spec = trim((string) $spec);

        if ($spec === '' || strtolower($spec) === 'off' || preg_match(self::pattern(), $spec) !== 1) {
            return false;
        }

        $now = $localNow->format('H:i');

        foreach (explode(',', $spec) as $window) {
            [$from, $until] = array_map('trim', explode('-', $window));

            if ($now >= $from && $now < $until) {
                return true;
            }
        }

        return false;
    }
}
