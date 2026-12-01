<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People;

use App\Emergency\Sms\PhoneNumber;
use App\Models\Site;
use App\Models\User;
use App\People\Models\PeopleSyncRun;
use App\People\Models\Person;
use App\People\Models\PersonGroup;
use App\People\Models\PersonPresence;
use App\People\Sources\AttendanceRecord;
use App\People\Sources\GroupRecord;
use App\People\Sources\SourceException;
use App\People\Sources\StaffShiftRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Copies students and staff from the configured sources into the people tables
 * (docs/fork/sis-workforce-roll-call.md). Each part runs on its own, records a run with counts
 * and an error code, and changes nothing when its source cannot be read in full.
 * Names never reach logs or the run table.
 */
class PeopleSync
{
    public function __construct(
        private readonly PeopleSources $sources,
        private readonly SiteMapping $mapping,
    ) {}

    /**
     * Runs one part. Null when the part's source is not configured or the part is already running.
     */
    public function run(string $part): ?PeopleSyncRun
    {
        $driver = match ($part) {
            PeopleSyncRun::STUDENTS, PeopleSyncRun::ATTENDANCE => $this->sources->students()?->driver(),
            PeopleSyncRun::STAFF, PeopleSyncRun::STAFF_TODAY => $this->sources->staff()?->driver(),
            default => throw new \InvalidArgumentException('Unknown people sync part.'),
        };

        if ($driver === null) {
            return null;
        }

        $lock = Cache::lock('people-sync:'.$part, 900);

        if (! $lock->get()) {
            return null;
        }

        $run = PeopleSyncRun::query()->create([
            'part' => $part,
            'driver' => $driver,
            'status' => PeopleSyncRun::RUNNING,
            'started_at' => now(),
        ]);

        try {
            $counts = match ($part) {
                PeopleSyncRun::STUDENTS => $this->students(),
                PeopleSyncRun::ATTENDANCE => $this->attendance(),
                PeopleSyncRun::STAFF => $this->staff(),
                PeopleSyncRun::STAFF_TODAY => $this->staffToday(),
            };

            $run->update(['status' => PeopleSyncRun::OK, 'finished_at' => now(), 'counts' => $counts]);
        } catch (Throwable $exception) {
            $code = $exception instanceof SourceException ? $exception->getMessage() : class_basename($exception);
            $run->update(['status' => PeopleSyncRun::FAILED, 'finished_at' => now(), 'error_code' => substr($code, 0, 64)]);
            Log::warning('People sync failed.', ['part' => $part, 'driver' => $driver, 'error' => $code]);
        } finally {
            $lock->release();
        }

        return $run->refresh();
    }

    /**
     * Students and house groups. Students at campuses no site maps are not stored.
     *
     * @return array<string, int>
     */
    private function students(): array
    {
        $source = $this->sources->students();
        $students = $this->listOf($source->students());
        $skipped = $source->skipped();
        $groups = $this->listOf($source->groups());
        $skipped += $source->skipped();
        $campuses = $this->mapping->campusSites();

        $rows = [];
        $unmapped = 0;
        // Whole seconds: rows stored in this run must not compare as older than $now.
        $now = now()->startOfSecond();

        foreach ($students as $student) {
            $siteId = $campuses[strtolower($student->campusCode)] ?? null;

            if ($siteId === null) {
                $unmapped++;

                continue;
            }

            $rows[$student->studentId] = [
                'type' => Person::STUDENT,
                'external_id' => $student->studentId,
                'site_id' => $siteId,
                'first_name' => $student->firstName,
                'last_name' => $student->lastName,
                'group_code' => $student->groupCode,
                'year_level' => $student->yearLevel,
                'mobile' => null,
            ];
        }

        $feedIds = array_map(fn ($student): string => $student->studentId, $students);
        $this->guardAgainstDrop(Person::STUDENT, $feedIds);

        $counts = DB::transaction(function () use ($rows, $groups, $campuses, $now): array {
            $counts = $this->store(Person::STUDENT, array_values($rows), $now);
            $counts['groups'] = $this->storeGroups($groups, $campuses);

            return $counts;
        });

        $this->purgeOldRuns();

        return [...$counts, 'received' => count($students), 'unmapped' => $unmapped, 'skipped' => $skipped];
    }

    /**
     * Today's roll marks: the latest mark of today per student. Students without a mark today
     * get no row ("not marked yet").
     *
     * @return array<string, int>
     */
    private function attendance(): array
    {
        $source = $this->sources->students();
        $records = $this->listOf($source->attendance());
        $skipped = $source->skipped();
        $people = Person::query()->where('type', Person::STUDENT)->where('is_active', true)
            ->whereNotNull('site_id')->get(['id', 'external_id', 'site_id'])->keyBy('external_id');
        $sites = Site::query()->whereIn('id', $people->pluck('site_id')->unique())->get()->keyBy('id');
        $byId = $people->keyBy('id');
        $now = now();

        /** @var array<int, AttendanceRecord> $latest */
        $latest = [];
        $otherDays = 0;

        foreach ($records as $record) {
            $person = $people->get($record->studentId);

            if ($person === null) {
                continue;
            }

            $timezone = $this->timezone($sites->get($person->site_id));

            if (! $record->markedAt->timezone($timezone)->isSameDay($now->copy()->timezone($timezone))) {
                $otherDays++;

                continue;
            }

            $current = $latest[$person->id] ?? null;

            if ($current === null || $record->markedAt->greaterThanOrEqualTo($current->markedAt)) {
                $latest[$person->id] = $record;
            }
        }

        $rows = [];

        foreach ($latest as $personId => $record) {
            $person = $byId[$personId];
            $rows[] = [
                'person_id' => $personId,
                'site_id' => $person->site_id,
                'date' => $now->copy()->timezone($this->timezone($sites->get($person->site_id)))->toDateString(),
                'status' => $record->status,
                'session' => $record->session,
                'starts_at' => null,
                'ends_at' => null,
                'as_of' => $now,
            ];
        }

        DB::transaction(function () use ($rows): void {
            $this->clearPresence(Person::STUDENT);

            foreach (array_chunk($rows, 500) as $chunk) {
                PersonPresence::query()->insert($chunk);
            }
        });

        return [
            'received' => count($records),
            'marked' => count($rows),
            'present' => count(array_filter($rows, fn (array $row): bool => $row['status'] !== PersonPresence::ABSENT)),
            'absent' => count(array_filter($rows, fn (array $row): bool => $row['status'] === PersonPresence::ABSENT)),
            'other_days' => $otherDays,
            'skipped' => $skipped,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function staff(): array
    {
        $source = $this->sources->staff();
        $staff = $this->listOf($source->staff());
        $skipped = $source->skipped();
        $now = now()->startOfSecond();
        $rows = [];

        foreach ($staff as $member) {
            $mobile = PhoneNumber::toMobileE164($member->mobile);
            $rows[$member->staffId] = [
                'type' => Person::STAFF,
                'external_id' => $member->staffId,
                'site_id' => null,
                'first_name' => $member->firstName,
                'last_name' => $member->lastName,
                'group_code' => null,
                'year_level' => null,
                'mobile' => $mobile !== null ? Crypt::encryptString($mobile) : null,
            ];
        }

        $this->guardAgainstDrop(Person::STAFF, array_keys($rows));
        $counts = DB::transaction(fn (): array => $this->store(Person::STAFF, array_values($rows), $now));

        return [
            ...$counts,
            'received' => count($staff),
            'with_mobile' => count(array_filter($rows, fn (array $row): bool => $row['mobile'] !== null)),
            'skipped' => $skipped,
        ];
    }

    /**
     * Roster shifts and relief clock-ins for today at mapped workforce locations.
     *
     * @return array<string, int>
     */
    private function staffToday(): array
    {
        $source = $this->sources->staff();
        $records = $this->listOf($source->today());
        $skipped = $source->skipped();
        $locations = $this->mapping->locationSites();
        $sites = Site::query()->whereIn('id', array_unique(array_values($locations)))->get()->keyBy('id');
        $people = Person::query()->where('type', Person::STAFF)->where('is_active', true)->pluck('id', 'external_id');
        $now = now();
        $rows = [];
        $unknown = 0;
        $unmapped = 0;
        $otherDays = 0;

        foreach ($records as $record) {
            $siteId = $locations[strtolower($record->locationCode)] ?? null;
            $personId = $people[$record->staffId] ?? null;

            if ($siteId === null) {
                $unmapped++;

                continue;
            }

            if ($personId === null) {
                $unknown++;

                continue;
            }

            $timezone = $this->timezone($sites->get($siteId));
            $today = $now->copy()->timezone($timezone);

            if (! $this->onDay($record, $today)) {
                $otherDays++;

                continue;
            }

            $rows[] = [
                'person_id' => $personId,
                'site_id' => $siteId,
                'date' => $today->toDateString(),
                'status' => $record->kind === StaffShiftRecord::RELIEF ? PersonPresence::RELIEF : PersonPresence::ROSTERED,
                'session' => null,
                'starts_at' => $record->startsAt->timezone((string) config('app.timezone'))->toDateTimeString(),
                'ends_at' => $record->endsAt?->timezone((string) config('app.timezone'))->toDateTimeString(),
                'as_of' => $now,
            ];
        }

        DB::transaction(function () use ($rows): void {
            $this->clearPresence(Person::STAFF);

            foreach (array_chunk($rows, 500) as $chunk) {
                PersonPresence::query()->insert($chunk);
            }
        });

        return [
            'received' => count($records),
            'stored' => count($rows),
            'relief' => count(array_filter($rows, fn (array $row): bool => $row['status'] === PersonPresence::RELIEF)),
            'unknown_staff' => $unknown,
            'unmapped' => $unmapped,
            'other_days' => $otherDays,
            'skipped' => $skipped,
        ];
    }

    /**
     * A broken or empty export must not wipe the roll call: refuse a list sync that would
     * deactivate more than people.max_drop_percent of the active people of this type.
     *
     * @param  list<string>  $feedIds
     */
    private function guardAgainstDrop(string $type, array $feedIds): void
    {
        $active = Person::query()->where('type', $type)->where('is_active', true)->pluck('external_id')->all();

        if (count($active) < 20) {
            return;
        }

        $missing = count(array_diff($active, $feedIds));
        $limit = max(0, min(100, (int) config('people.max_drop_percent', 50)));

        if ($missing * 100 > count($active) * $limit) {
            throw SourceException::code('SUSPICIOUS_DROP');
        }
    }

    /**
     * Upserts the feed, deactivates people no longer in it and removes people who left more
     * than people.keep_left_days ago.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function store(string $type, array $rows, Carbon $now): array
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $chunk = array_map(fn (array $row): array => [...$row, 'is_active' => true, 'left_at' => null, 'synced_at' => $now], $chunk);
            Person::query()->upsert($chunk, ['type', 'external_id'], [
                'site_id', 'first_name', 'last_name', 'group_code', 'year_level', 'mobile', 'is_active', 'left_at', 'synced_at',
            ]);
        }

        $deactivated = Person::query()->where('type', $type)->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('synced_at')->orWhere('synced_at', '<', $now))
            ->update(['is_active' => false, 'left_at' => $now, 'updated_at' => $now]);

        $removed = Person::query()->where('type', $type)->where('is_active', false)
            ->where('left_at', '<', $now->copy()->subDays(max(0, (int) config('people.keep_left_days', 7))))
            ->delete();

        return [
            'active' => count($rows),
            'deactivated' => $deactivated,
            'removed' => $removed,
        ];
    }

    /**
     * @param  list<GroupRecord>  $groups
     * @param  array<string, int>  $campuses
     */
    private function storeGroups(array $groups, array $campuses): int
    {
        $emails = array_values(array_unique(array_filter(array_map(fn ($group): ?string => $group->teacherEmail !== null ? strtolower($group->teacherEmail) : null, $groups))));
        $teachers = $emails === [] ? collect() : User::query()->where('is_active', true)
            ->whereIn(DB::raw('lower(email)'), $emails)->get(['id', 'email'])
            ->keyBy(fn (User $user): string => strtolower((string) $user->email));

        $kept = [];

        foreach ($groups as $group) {
            $siteId = $campuses[strtolower($group->campusCode)] ?? null;

            if ($siteId === null) {
                continue;
            }

            $model = PersonGroup::query()->updateOrCreate(
                ['site_id' => $siteId, 'code' => $group->groupCode],
                [
                    'name' => $group->groupName,
                    'teacher_user_id' => $group->teacherEmail !== null ? $teachers->get(strtolower($group->teacherEmail))?->getKey() : null,
                ],
            );
            $kept[] = $model->getKey();
        }

        PersonGroup::query()->whereNotIn('id', $kept)->delete();

        return count($kept);
    }

    private function clearPresence(string $type): void
    {
        PersonPresence::query()
            ->whereIn('person_id', Person::query()->select('id')->where('type', $type))
            ->delete();
    }

    private function onDay(StaffShiftRecord $record, Carbon $localNow): bool
    {
        $timezone = $localNow->getTimezone();
        $start = $record->startsAt->timezone($timezone);
        $end = $record->endsAt?->timezone($timezone);

        // A shift counts for today when it starts today, or started earlier and runs into today.
        return $start->isSameDay($localNow) || ($start->lessThan($localNow) && $end !== null && $end->greaterThanOrEqualTo($localNow->copy()->startOfDay()));
    }

    private function timezone(?Site $site): string
    {
        return $site?->timezone ?: (string) config('app.timezone');
    }

    private function purgeOldRuns(): void
    {
        $days = max(1, (int) config('privacy.run_log_retention_days', 1095));
        PeopleSyncRun::query()->where('started_at', '<', now()->subDays($days))->delete();
    }

    /**
     * Reads a source in full before anything is changed, so a failure mid-read changes nothing.
     *
     * @template T
     *
     * @param  iterable<T>  $items
     * @return list<T>
     */
    private function listOf(iterable $items): array
    {
        return is_array($items) ? array_values($items) : iterator_to_array($items, false);
    }
}
