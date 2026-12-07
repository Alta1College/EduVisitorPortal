<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People;

use App\People\Models\PeopleSyncRun;
use App\People\Sources\Csv\CsvFile;
use App\People\Sources\Csv\CsvStaffSource;
use App\People\Sources\Csv\CsvStudentSource;
use App\People\Sources\ReadyWorkforce\ReadyWorkforceStaffSource;
use App\People\Sources\Sql\SqlViewStudentSource;
use App\People\Sources\StaffSource;
use App\People\Sources\StudentSource;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the configured drivers. Null when the feature is off or the driver is "none".
 */
class PeopleSources
{
    public function enabled(): bool
    {
        return (bool) config('people.enabled');
    }

    public function students(): ?StudentSource
    {
        if (! $this->enabled()) {
            return null;
        }

        return match ((string) config('people.students_driver')) {
            'csv' => new CsvStudentSource($this->csv()),
            'synergetic_sql' => new SqlViewStudentSource(
                DB::connection(SqlViewStudentSource::CONNECTION),
                self::identifier((string) config('people.sis.schema'), 'dbo'),
                (string) (config('people.sis.timezone') ?: config('app.timezone')),
                self::identifier((string) config('people.sis.view_prefix'), ''),
            ),
            default => null,
        };
    }

    public function staff(): ?StaffSource
    {
        if (! $this->enabled()) {
            return null;
        }

        return match ((string) config('people.staff_driver')) {
            'csv' => new CsvStaffSource($this->csv()),
            'ready_workforce' => new ReadyWorkforceStaffSource([
                'base_url' => (string) config('people.workforce.base_url'),
                'client_id' => config('people.workforce.client_id'),
                'client_secret' => config('people.workforce.client_secret'),
                'scopes' => (string) config('people.workforce.scopes'),
                'timezone' => (string) (config('people.workforce.timezone') ?: config('app.timezone')),
                'mobile_numbers' => (bool) config('people.workforce.mobile_numbers', false),
                'page_size' => (int) config('people.workforce.page_size', 200),
                'timeout' => (int) config('people.workforce.timeout', 20),
            ]),
            default => null,
        };
    }

    /**
     * Settings page summary: drivers and the last run of each part.
     *
     * @return list<string>
     */
    public function statusLines(): array
    {
        if (! $this->enabled()) {
            return [__('Ausgeschaltet (PEOPLE_SOURCES_ENABLED).')];
        }

        $lines = [
            __('Schüler: :driver', ['driver' => $this->students()?->driver() ?? __('keine Quelle')]),
            __('Personal: :driver', ['driver' => $this->staff()?->driver() ?? __('keine Quelle')]),
        ];

        foreach (PeopleSyncRun::PARTS as $part) {
            $run = PeopleSyncRun::query()->where('part', $part)->latest('started_at')->first();

            if ($run !== null) {
                $lines[] = __(':part: :status, :time', [
                    'part' => $part,
                    'status' => $run->status === PeopleSyncRun::FAILED ? __('fehlgeschlagen (:code)', ['code' => $run->error_code]) : $run->status,
                    'time' => $run->started_at->timezone((string) config('app.timezone'))->format('Y-m-d H:i'),
                ]);
            }
        }

        return $lines;
    }

    private function csv(): CsvFile
    {
        return new CsvFile((string) config('people.csv.path'), (int) config('people.csv.max_bytes'));
    }

    /**
     * A schema or view-name prefix from the environment, used inside SQL: letters, digits and _
     * only, otherwise the fallback.
     */
    private static function identifier(string $value, string $fallback): string
    {
        return preg_match('/^[A-Za-z0-9_]*$/', $value) === 1 ? $value : $fallback;
    }
}
