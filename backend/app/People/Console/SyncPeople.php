<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Console;

use App\People\Models\PeopleSyncRun;
use App\People\PeopleSources;
use App\People\PeopleSync;
use App\People\SiteMapping;
use App\People\TimeWindows;
use Illuminate\Console\Command;

/**
 * Syncs students and staff from the configured sources (docs/fork/sis-workforce-roll-call.md).
 * "nightly" runs the lists; "windows" runs attendance and today's staff when any mapped site is
 * inside its attendance windows or school hours (scheduled every 15 minutes).
 */
class SyncPeople extends Command
{
    protected $signature = 'visitorportal:people:sync {part=all : all, nightly, windows, students, attendance, staff or staff_today}';

    protected $description = 'Sync students and staff for emergency roll calls';

    public function handle(PeopleSources $sources, PeopleSync $sync, SiteMapping $mapping): int
    {
        if (! $sources->enabled()) {
            $this->info('People sources are switched off (PEOPLE_SOURCES_ENABLED).');

            return self::SUCCESS;
        }

        $part = (string) $this->argument('part');
        $parts = match ($part) {
            'all' => PeopleSyncRun::PARTS,
            'nightly' => [PeopleSyncRun::STUDENTS, PeopleSyncRun::STAFF],
            'windows' => $this->dueParts($mapping),
            default => in_array($part, PeopleSyncRun::PARTS, true) ? [$part] : null,
        };

        if ($parts === null) {
            $this->error('Unknown part.');

            return self::INVALID;
        }

        $failed = false;

        foreach ($parts as $name) {
            $run = $sync->run($name);

            if ($run === null) {
                $this->line("{$name}: not configured or already running.");

                continue;
            }

            $failed = $failed || $run->status === PeopleSyncRun::FAILED;
            $summary = $run->status === PeopleSyncRun::OK
                ? collect($run->counts ?? [])->map(fn ($count, $key): string => "{$key} {$count}")->implode(', ')
                : (string) $run->error_code;
            $this->line("{$name}: {$run->status} ({$summary})");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function dueParts(SiteMapping $mapping): array
    {
        $attendance = false;
        $staffToday = false;

        foreach ($mapping->sites() as $site) {
            $now = now($site->timezone ?: (string) config('app.timezone'));

            if ($mapping->setting($site, SiteMapping::CAMPUS_CODES) !== null
                && TimeWindows::contains($mapping->setting($site, SiteMapping::ATTENDANCE_WINDOWS), $now)) {
                $attendance = true;
            }

            if ($mapping->setting($site, SiteMapping::LOCATION_IDS) !== null
                && TimeWindows::contains($mapping->setting($site, SiteMapping::SCHOOL_HOURS), $now)) {
                $staffToday = true;
            }
        }

        return array_values(array_filter([
            $attendance ? PeopleSyncRun::ATTENDANCE : null,
            $staffToday ? PeopleSyncRun::STAFF_TODAY : null,
        ]));
    }
}
