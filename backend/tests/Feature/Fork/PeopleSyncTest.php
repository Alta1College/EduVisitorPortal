<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Tests\Feature\Fork;

use App\Models\Site;
use App\Models\User;
use App\People\Models\PeopleSyncRun;
use App\People\Models\Person;
use App\People\Models\PersonGroup;
use App\People\Models\PersonPresence;
use App\People\SiteMapping;
use App\People\TimeWindows;
use App\Settings\SettingsRegistry;
use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Students and staff synced for emergency roll calls (docs/fork/sis-workforce-roll-call.md),
 * PR 1: tables, CSV sources, site mapping, sync runs and the feature switch. Made-up people only.
 */
class PeopleSyncTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Australia/Sydney';

    private string $folder;

    private Site $north;

    private Site $south;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = storage_path('framework/testing/people-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->folder);

        config([
            'people.enabled' => true,
            'people.students_driver' => 'csv',
            'people.staff_driver' => 'csv',
            'people.csv.path' => $this->folder,
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:30', self::TZ));

        $this->north = Site::factory()->create(['name' => 'North', 'timezone' => self::TZ]);
        $this->south = Site::factory()->create(['name' => 'South', 'timezone' => self::TZ]);
        $settings = app(SettingsRepository::class);
        $settings->saveSite($this->north, [SiteMapping::CAMPUS_CODES => 'NTH', SiteMapping::LOCATION_IDS => '12, 14'], null);
        $settings->saveSite($this->south, [SiteMapping::CAMPUS_CODES => 'sth'], null);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    public function test_nothing_runs_while_switched_off(): void
    {
        config(['people.enabled' => false]);
        $this->studentsCsv([['S1', 'Ada', '', 'Example', '7', 'NTH', 'RED']]);

        $this->artisan('visitorportal:people:sync')->assertSuccessful();

        $this->assertSame(0, Person::query()->count());
        $this->assertSame(0, PeopleSyncRun::query()->count());
    }

    public function test_students_and_house_groups_are_synced_for_mapped_campuses_only(): void
    {
        $teacher = User::factory()->create(['email' => 'teacher.one@school.example', 'is_active' => true]);
        $this->studentsCsv([
            ['S1', 'Adalind', 'Ada', 'Example', '7', 'NTH', 'RED'],
            ['S2', 'Ben', '', 'Sample', '8', 'sth', 'BLUE'],
            ['S3', 'Cleo', '', 'Other', '9', 'EAST', 'GREEN'],
            ['', 'Broken', '', 'Row', '9', 'NTH', 'RED'],
        ]);
        $this->groupsCsv([
            ['RED', 'NTH', 'Red House', 'Teacher.One@School.example'],
            ['BLUE', 'STH', 'Blue House', 'nobody@school.example'],
            ['GREEN', 'EAST', 'Green House', ''],
        ]);

        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertSuccessful();

        $ada = Person::query()->where('external_id', 'S1')->firstOrFail();
        $this->assertSame('Ada', $ada->first_name, 'preferred name wins');
        $this->assertSame($this->north->getKey(), $ada->site_id);
        $this->assertSame('RED', $ada->group_code);
        $this->assertSame($this->south->getKey(), Person::query()->where('external_id', 'S2')->value('site_id'));
        $this->assertNull(Person::query()->where('external_id', 'S3')->first(), 'unmapped campus is not stored');

        $red = PersonGroup::query()->where('code', 'RED')->firstOrFail();
        $this->assertSame($this->north->getKey(), $red->site_id);
        $this->assertSame($teacher->getKey(), $red->teacher_user_id, 'teacher matched by e-mail, any case');
        $this->assertNull(PersonGroup::query()->where('code', 'BLUE')->value('teacher_user_id'));
        $this->assertSame(2, PersonGroup::query()->count());

        $run = PeopleSyncRun::query()->sole();
        $this->assertSame(PeopleSyncRun::OK, $run->status);
        $this->assertSame('csv', $run->driver);
        $this->assertSame(['active' => 2, 'deactivated' => 0, 'removed' => 0, 'groups' => 2, 'received' => 3, 'unmapped' => 1, 'skipped' => 1], $run->counts);
        $this->assertStringNotContainsString('Ada', (string) json_encode($run->getAttributes()));
    }

    public function test_students_who_leave_are_deactivated_then_removed_and_can_return(): void
    {
        $this->groupsCsv([]);
        $this->studentsCsv([['S1', 'Ada', '', 'Example', '7', 'NTH', 'RED'], ['S2', 'Ben', '', 'Sample', '8', 'NTH', 'RED']]);
        $this->artisan('visitorportal:people:sync', ['part' => 'students']);

        $this->travel(1)->days();
        $this->studentsCsv([['S1', 'Ada', '', 'Example', '7', 'NTH', 'RED']]);
        $this->artisan('visitorportal:people:sync', ['part' => 'students']);

        $ben = Person::query()->where('external_id', 'S2')->firstOrFail();
        $this->assertFalse($ben->is_active);
        $this->assertNotNull($ben->left_at);

        $this->travel(8)->days();
        $this->artisan('visitorportal:people:sync', ['part' => 'students']);
        $this->assertNull(Person::query()->where('external_id', 'S2')->first(), 'removed after keep_left_days');

        $this->studentsCsv([['S1', 'Ada', '', 'Example', '7', 'NTH', 'RED'], ['S2', 'Ben', '', 'Sample', '8', 'NTH', 'RED']]);
        $this->artisan('visitorportal:people:sync', ['part' => 'students']);
        $this->assertTrue(Person::query()->where('external_id', 'S2')->firstOrFail()->is_active);
        $this->assertTrue(Person::query()->where('external_id', 'S1')->firstOrFail()->is_active);
    }

    public function test_a_list_that_would_drop_most_students_is_rejected(): void
    {
        $this->groupsCsv([]);
        $rows = [];

        for ($i = 1; $i <= 30; $i++) {
            $rows[] = ["S{$i}", "Student{$i}", '', 'Example', '7', 'NTH', 'RED'];
        }

        $this->studentsCsv($rows);
        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertSuccessful();

        $this->studentsCsv(array_slice($rows, 0, 5));
        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertFailed();

        $this->assertSame(30, Person::query()->where('is_active', true)->count());
        $run = PeopleSyncRun::query()->latest('id')->firstOrFail();
        $this->assertSame(PeopleSyncRun::FAILED, $run->status);
        $this->assertSame('SUSPICIOUS_DROP', $run->error_code);
    }

    public function test_an_export_with_missing_columns_changes_nothing(): void
    {
        $this->groupsCsv([]);
        $this->studentsCsv([['S1', 'Ada', '', 'Example', '7', 'NTH', 'RED']]);
        $this->artisan('visitorportal:people:sync', ['part' => 'students']);

        File::put($this->folder.'/students.csv', "student_id,first_name\nS9,Zed\n");
        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertFailed();

        $this->assertSame(['S1'], Person::query()->where('is_active', true)->pluck('external_id')->all());
        $this->assertSame('CSV_HEADER', PeopleSyncRun::query()->latest('id')->value('error_code'));

        File::delete($this->folder.'/students.csv');
        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertFailed();
        $this->assertSame('CSV_MISSING', PeopleSyncRun::query()->latest('id')->value('error_code'));
    }

    public function test_attendance_keeps_the_latest_mark_of_today(): void
    {
        $this->groupsCsv([]);
        $this->studentsCsv([
            ['S1', 'Ada', '', 'Example', '7', 'NTH', 'RED'],
            ['S2', 'Ben', '', 'Sample', '8', 'NTH', 'RED'],
            ['S3', 'Cleo', '', 'Other', '9', 'NTH', 'RED'],
        ]);
        $this->artisan('visitorportal:people:sync', ['part' => 'students']);

        $stale = Person::query()->where('external_id', 'S3')->firstOrFail();
        PersonPresence::query()->create([
            'person_id' => $stale->getKey(), 'site_id' => $this->north->getKey(), 'date' => '2026-12-01',
            'status' => PersonPresence::PRESENT, 'as_of' => now()->subDay(),
        ]);

        $this->csv('attendance_today.csv', ['student_id', 'session', 'status', 'marked_at'], [
            ['S1', 'AM', 'absent', '2026-12-02T08:50:00+11:00'],
            ['S1', 'pm', 'Present', '2026-12-02T13:20:00+11:00'],
            ['S2', 'AM', 'late', '2026-12-02T08:55:00+11:00'],
            ['S3', 'PM', 'present', '2026-12-01T13:20:00+11:00'],
            ['S4', 'AM', 'present', '2026-12-02T08:50:00+11:00'],
            ['S2', 'AM', 'maybe', '2026-12-02T08:56:00+11:00'],
        ]);

        $this->artisan('visitorportal:people:sync', ['part' => 'attendance'])->assertSuccessful();

        $marks = PersonPresence::query()->with('person')->get()->keyBy(fn (PersonPresence $row): string => $row->person->external_id);
        $this->assertSame(['S1', 'S2'], $marks->keys()->sort()->values()->all(), 'yesterday removed, S3 not marked today');
        $this->assertSame('present', $marks['S1']->status);
        $this->assertSame('PM', $marks['S1']->session);
        $this->assertSame('late', $marks['S2']->status);
        $this->assertSame('2026-12-02', $marks['S1']->date->toDateString());

        $counts = PeopleSyncRun::query()->latest('id')->value('counts');
        $this->assertSame(1, $counts['other_days']);
        $this->assertSame(1, $counts['skipped']);
    }

    public function test_staff_mobiles_are_normalised_and_encrypted(): void
    {
        $this->csv('staff.csv', ['staff_id', 'first_name', 'last_name', 'mobile'], [
            ['E1', 'Dana', 'Example', '0412 345 678'],
            ['E2', 'Eli', 'Sample', '08 9123 4567'],
            ['E3', 'Fay', '', ''],
        ]);

        $this->artisan('visitorportal:people:sync', ['part' => 'staff'])->assertSuccessful();

        $dana = Person::query()->where('external_id', 'E1')->firstOrFail();
        $this->assertSame(Person::STAFF, $dana->type);
        $this->assertNull($dana->site_id);
        $this->assertSame('+61412345678', $dana->mobile);
        $this->assertStringNotContainsString('412345678', (string) DB::table('people')->where('id', $dana->getKey())->value('mobile'));
        $this->assertNull(Person::query()->where('external_id', 'E2')->firstOrFail()->mobile, 'landline is not a mobile');
        $this->assertArrayNotHasKey('mobile', $dana->toArray());
        $this->assertSame(1, PeopleSyncRun::query()->latest('id')->value('counts')['with_mobile']);
    }

    public function test_staff_today_maps_locations_and_ignores_other_days(): void
    {
        $this->csv('staff.csv', ['staff_id', 'first_name', 'last_name', 'mobile'], [
            ['E1', 'Dana', 'Example', ''], ['E2', 'Eli', 'Sample', ''], ['E3', 'Fay', 'Other', ''],
        ]);
        $this->artisan('visitorportal:people:sync', ['part' => 'staff']);

        $this->csv('staff_today.csv', ['staff_id', 'location_id', 'kind', 'starts_at', 'ends_at'], [
            ['E1', '12', 'rostered', '2026-12-02T08:00:00+11:00', '2026-12-02T16:00:00+11:00'],
            ['E2', '14', 'relief', '2026-12-02T08:40:00+11:00', ''],
            ['E3', '99', 'rostered', '2026-12-02T08:00:00+11:00', '2026-12-02T16:00:00+11:00'],
            ['E3', '12', 'rostered', '2026-12-03T08:00:00+11:00', '2026-12-03T16:00:00+11:00'],
            ['E9', '12', 'rostered', '2026-12-02T08:00:00+11:00', '2026-12-02T16:00:00+11:00'],
            ['E1', '12', 'holiday', '2026-12-02T08:00:00+11:00', ''],
        ]);

        $this->artisan('visitorportal:people:sync', ['part' => 'staff_today'])->assertSuccessful();

        $rows = PersonPresence::query()->with('person')->get()->keyBy(fn (PersonPresence $row): string => $row->person->external_id);
        $this->assertSame(['E1', 'E2'], $rows->keys()->sort()->values()->all());
        $this->assertSame(PersonPresence::ROSTERED, $rows['E1']->status);
        $this->assertSame(PersonPresence::RELIEF, $rows['E2']->status);
        $this->assertNull($rows['E2']->ends_at);
        $this->assertSame($this->north->getKey(), $rows['E2']->site_id);
        $this->assertTrue($rows['E1']->starts_at->equalTo(CarbonImmutable::parse('2026-12-02T08:00:00+11:00')));

        $counts = PeopleSyncRun::query()->latest('id')->value('counts');
        $this->assertSame(['received' => 5, 'stored' => 2, 'relief' => 1, 'unknown_staff' => 1, 'unmapped' => 1, 'other_days' => 1, 'skipped' => 1], $counts);
    }

    public function test_windows_run_only_the_parts_that_are_due(): void
    {
        $settings = app(SettingsRepository::class);
        $settings->saveSite($this->north, [SiteMapping::ATTENDANCE_WINDOWS => '08:45-09:45', SiteMapping::SCHOOL_HOURS => 'off'], null);
        $settings->saveSite($this->south, [SiteMapping::ATTENDANCE_WINDOWS => 'off'], null);
        $this->csv('attendance_today.csv', ['student_id', 'session', 'status', 'marked_at'], []);
        $this->csv('staff_today.csv', ['staff_id', 'location_id', 'kind', 'starts_at', 'ends_at'], []);

        $this->artisan('visitorportal:people:sync', ['part' => 'windows'])->assertSuccessful();
        $this->assertSame([PeopleSyncRun::ATTENDANCE], PeopleSyncRun::query()->pluck('part')->all());

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', self::TZ));
        $settings->saveSite($this->north, [SiteMapping::SCHOOL_HOURS => '07:00-17:00'], null);
        $this->artisan('visitorportal:people:sync', ['part' => 'windows'])->assertSuccessful();
        $this->assertSame([PeopleSyncRun::ATTENDANCE, PeopleSyncRun::STAFF_TODAY], PeopleSyncRun::query()->orderBy('id')->pluck('part')->all());
    }

    public function test_time_windows_and_code_lists_are_validated(): void
    {
        $at = CarbonImmutable::parse('2026-12-02 13:20', self::TZ);
        $this->assertTrue(TimeWindows::contains('08:45-09:45, 13:15-14:15', $at));
        $this->assertFalse(TimeWindows::contains('08:45-09:45', $at));
        $this->assertFalse(TimeWindows::contains('off', $at));
        $this->assertFalse(TimeWindows::contains('13:20', $at));

        $rules = fn (string $key): array => SettingsRegistry::get($key)->rules;
        $this->assertTrue(Validator::make(['v' => '08:45-09:45,13:15-14:15'], ['v' => $rules(SiteMapping::ATTENDANCE_WINDOWS)])->passes());
        $this->assertTrue(Validator::make(['v' => 'OFF'], ['v' => $rules(SiteMapping::SCHOOL_HOURS)])->passes());
        $this->assertFalse(Validator::make(['v' => '8:45-9:45'], ['v' => $rules(SiteMapping::ATTENDANCE_WINDOWS)])->passes());
        $this->assertTrue(Validator::make(['v' => 'NTH, sth-2'], ['v' => $rules(SiteMapping::CAMPUS_CODES)])->passes());
        $this->assertFalse(Validator::make(['v' => 'NTH;STH'], ['v' => $rules(SiteMapping::LOCATION_IDS)])->passes());
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function studentsCsv(array $rows): void
    {
        $this->csv('students.csv', ['student_id', 'first_name', 'preferred_name', 'last_name', 'year_level', 'campus_code', 'group_code'], $rows);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function groupsCsv(array $rows): void
    {
        $this->csv('groups.csv', ['group_code', 'campus_code', 'group_name', 'teacher_email'], $rows);
    }

    /**
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     */
    private function csv(string $name, array $header, array $rows): void
    {
        $handle = fopen($this->folder.'/'.$name, 'wb');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $header, escape: '');

        foreach ($rows as $row) {
            fputcsv($handle, $row, escape: '');
        }

        fclose($handle);
    }
}
