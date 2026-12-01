<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources\Csv;

use App\People\Sources\SourceException;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Reads one CSV export (UTF-8, comma-separated, header row) from the people folder.
 * Header names are matched case-insensitively; extra columns are ignored, so an export may
 * carry more than the portal reads, but only the listed columns are ever kept.
 */
final class CsvFile
{
    public function __construct(
        private readonly string $folder,
        private readonly int $maxBytes,
    ) {}

    /**
     * @param  list<string>  $required
     * @return \Generator<int, array<string, string>>
     */
    public function rows(string $name, array $required): \Generator
    {
        $path = rtrim($this->folder, '/\\').DIRECTORY_SEPARATOR.$name;

        if (! is_file($path) || ! is_readable($path)) {
            throw SourceException::code('CSV_MISSING');
        }

        if (filesize($path) > $this->maxBytes) {
            throw SourceException::code('CSV_TOO_LARGE');
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw SourceException::code('CSV_UNREADABLE');
        }

        try {
            $header = fgetcsv($handle, escape: '');

            if (! is_array($header)) {
                throw SourceException::code('CSV_HEADER');
            }

            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            $columns = array_map(fn ($column): string => strtolower(trim((string) $column)), $header);

            if (array_diff($required, $columns) !== []) {
                throw SourceException::code('CSV_HEADER');
            }

            while (($row = fgetcsv($handle, escape: '')) !== false) {
                if ($row === [null]) {
                    continue; // blank line
                }

                $values = [];

                foreach ($columns as $index => $column) {
                    $values[$column] = trim((string) ($row[$index] ?? ''));
                }

                yield $values;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * A date/time in the export, read in the application timezone. Null when unreadable.
     */
    public static function time(string $value): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, (string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    public static function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
