<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources;

use RuntimeException;

/**
 * A source could not be read. The message is a short code (e.g. CSV_HEADER) that is safe to
 * store and log: it never contains names or other personal data.
 */
final class SourceException extends RuntimeException
{
    public static function code(string $code): self
    {
        return new self($code);
    }
}
