<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People;

use App\Emergency\RollCallEntry;
use App\Models\Site;
use App\People\Models\PeopleSyncRun;
use App\People\Models\Person;
use App\People\Models\PersonGroup;
use App\People\Models\PersonPresence;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Students and staff to put on a roll call at a site, from the last successful syncs
 * (docs/fork/sis-workforce-roll-call.md, "Who is on the roll call"). Never calls a source.
 *
 * - Students at the site who are not marked absent today. When nobody at the site has been
 *   marked yet today, every enrolled student is listed ("not marked yet"), so nobody is missed.
 * - Staff with a roster shift at the site that covers now, and relief staff clocked in at the
 *   site who have not clocked out.
 */
final class RollCallPeople
{
    /**
     * @return array{entries: list<array<string, mixed>>, students_as_of: ?Carbon, staff_as_of: ?Carbon, attendance_marked: ?bool}
     */
    public function snapshot(Site $site, ?CarbonInterface $now = null): array
    {
        $empty = ['entries' => [], 'students_as_of' => null, 'staff_as_of' => null, 'attendance_marked' => null];

        if (! config('people.enabled')) {
            return $empty;
        }

        $now ??= now();
        $today = $now->copy()->timezone($site->timezone ?: (string) config('app.timezone'))->toDateString();

        $students = $this->students($site, $today);
        $staff = $this->staff($site, $today, $now);

        return [
            'entries' => [...$students['entries'], ...$staff],
            'students_as_of' => $students['entries'] !== [] ? $this->lastOk(PeopleSyncRun::ATTENDANCE) : null,
            'staff_as_of' => $staff !== [] ? $this->lastOk(PeopleSyncRun::STAFF_TODAY) : null,
            'attendance_marked' => $students['entries'] !== [] ? $students['marked'] : null,
        ];
    }

    /**
     * @return array{entries: list<array<string, mixed>>, marked: bool}
     */
    private function students(Site $site, string $today): array
    {
        $people = Person::query()
            ->where('type', Person::STUDENT)->where('is_active', true)->where('site_id', $site->getKey())
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'group_code', 'year_level']);

        if ($people->isEmpty()) {
            return ['entries' => [], 'marked' => false];
        }

        $marks = PersonPresence::query()
            ->where('site_id', $site->getKey())->whereDate('date', $today)
            ->whereIn('status', [PersonPresence::PRESENT, PersonPresence::LATE, PersonPresence::ABSENT])
            ->pluck('status', 'person_id');
        $groups = PersonGroup::query()->where('site_id', $site->getKey())->pluck('name', 'code')
            ->mapWithKeys(fn (string $name, string $code): array => [strtolower($code) => $name]);

        $entries = [];

        foreach ($people as $person) {
            $mark = $marks[$person->id] ?? null;

            if ($mark === PersonPresence::ABSENT) {
                continue;
            }

            $entries[] = [
                'person_type' => RollCallEntry::TYPE_STUDENT,
                'person_id' => $person->id,
                'first_name' => $person->first_name,
                'last_name' => $person->last_name,
                'group_code' => $person->group_code,
                'group_name' => $person->group_code !== null ? ($groups[strtolower($person->group_code)] ?? $person->group_code) : null,
                'year_level' => $person->year_level,
                'presence' => $mark ?? RollCallEntry::PRESENCE_UNMARKED,
                'checked_in_at' => null,
            ];
        }

        return ['entries' => $entries, 'marked' => $marks->isNotEmpty()];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function staff(Site $site, string $today, CarbonInterface $now): array
    {
        $rows = PersonPresence::query()
            ->where('site_id', $site->getKey())->whereDate('date', $today)
            ->whereIn('status', [PersonPresence::ROSTERED, PersonPresence::RELIEF])
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->whereHas('person', fn ($q) => $q->where('is_active', true))
            ->with('person:id,first_name,last_name')
            ->orderBy('starts_at')
            ->get();

        $entries = [];

        // One entry per person, even with overlapping shifts or a shift and a clock-in.
        foreach ($rows->unique('person_id') as $row) {
            $entries[] = [
                'person_type' => RollCallEntry::TYPE_STAFF,
                'person_id' => $row->person_id,
                'first_name' => $row->person->first_name,
                'last_name' => $row->person->last_name,
                'group_code' => null,
                'group_name' => null,
                'year_level' => null,
                'presence' => $row->status,
                'checked_in_at' => $row->starts_at,
            ];
        }

        usort($entries, fn (array $a, array $b): int => [$a['first_name'], $a['last_name']] <=> [$b['first_name'], $b['last_name']]);

        return $entries;
    }

    private function lastOk(string $part): ?Carbon
    {
        $finished = PeopleSyncRun::query()->where('part', $part)->where('status', PeopleSyncRun::OK)->latest('finished_at')->value('finished_at');

        return $finished !== null ? Carbon::parse($finished) : null;
    }
}
