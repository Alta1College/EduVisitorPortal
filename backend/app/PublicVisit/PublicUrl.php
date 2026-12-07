<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\PublicVisit;

/**
 * Absolute addresses for links visitors open on their own devices (QR codes, emailed sign-out
 * links). Uses the "Public address" setting when set, otherwise APP_URL. Never the address of the
 * current request: its Host header is chosen by the client, and an emailed link must not point
 * to a domain someone else picked (review 2026-12, M6).
 */
final class PublicUrl
{
    public static function to(string $path): string
    {
        $base = config('organisation.public_url') ?: config('app.url');

        return rtrim((string) $base, '/').'/'.ltrim($path, '/');
    }
}
