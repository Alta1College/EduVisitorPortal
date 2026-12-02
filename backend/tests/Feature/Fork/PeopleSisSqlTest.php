<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Tests\Feature\Fork;

use App\Models\Site;
use App\People\Models\PeopleSyncRun;
use App\People\Models\Person;
use App\People\Models\PersonGroup;
use App\People\Models\PersonPresence;
use App\People\SiteMapping;
use App\People\Sources\Sql\SqlViewStudentSource;
use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tests\TestCase;

/**
 * PR 2: students from the SIS views (driver synergetic_sql). An in-memory SQLite database stands
 * in for SQL Server here, so CI needs no SQL Server; the real driver is checked by hand against a
 * SQL Server container (docs/fork/sis-workforce-roll-call.md). Made-up people only.
 */
class PeopleSisSqlTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Australia/Sydney';

    private Site $north;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'people.enabled' => true,
            'people.students_driver' => 'synergetic_sql',
            'people.sis.schema' => '',
            'people.sis.timezone' => self::TZ,
            'database.connections.'.SqlViewStudentSource::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge(SqlViewStudentSource::CONNECTION);

        $schema = Schema::connection(SqlViewStudentSource::CONNECTION);
        $schema->create('vp_students', function (Blueprint $table): void {
            $table->string('student_id');
            $table->string('first_name');
            $table->string('preferred_name')->nullable();
            $table->string('last_name')->nullable();
            $table->integer('year_level')->nullable();
            $table->string('campus_code');
            $table->string('group_code')->nullable();
            $table->string('date_of_birth')->nullable(); // must never be read
        });
        $schema->create('vp_groups', function (Blueprint $table): void {
            $table->string('group_code');
            $table->string('campus_code');
            $table->string('group_name');
            $table->string('teacher_email')->nullable();
        });
        $schema->create('vp_attendance_today', function (Blueprint $table): void {
            $table->string('student_id');
            $table->string('session');
            $table->string('status');
            $table->dateTime('marked_at');
        });

        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:30', self::TZ));
        $this->north = Site::factory()->create(['timezone' => self::TZ]);
        app(SettingsRepository::class)->saveSite($this->north, [SiteMapping::CAMPUS_CODES => 'NTH'], null);
    }

    protected function tearDown(): void
    {
        DB::purge(SqlViewStudentSource::CONNECTION);

        parent::tearDown();
    }

    public function test_students_groups_and_attendance_are_read_from_the_views(): void
    {
        $sis = DB::connection(SqlViewStudentSource::CONNECTION);
        $sis->table('vp_students')->insert([
            ['student_id' => 'S1', 'first_name' => 'Adalind', 'preferred_name' => 'Ada', 'last_name' => 'Example', 'year_level' => 7, 'campus_code' => 'NTH', 'group_code' => 'RED', 'date_of_birth' => '2014-01-01'],
            ['student_id' => 'S2', 'first_name' => 'Ben', 'preferred_name' => null, 'last_name' => 'Sample', 'year_level' => 8, 'campus_code' => 'NTH', 'group_code' => 'RED', 'date_of_birth' => null],
            ['student_id' => 'S3', 'first_name' => '', 'preferred_name' => null, 'last_name' => 'Nameless', 'year_level' => 8, 'campus_code' => 'NTH', 'group_code' => 'RED', 'date_of_birth' => null],
        ]);
        $sis->table('vp_groups')->insert(['group_code' => 'RED', 'campus_code' => 'NTH', 'group_name' => 'Red House', 'teacher_email' => null]);
        // Times without an offset, in the SIS timezone (as SQL Server datetime columns arrive).
        $sis->table('vp_attendance_today')->insert([
            ['student_id' => 'S1', 'session' => 'AM', 'status' => 'present', 'marked_at' => '2026-12-02 08:50:00'],
            ['student_id' => 'S2', 'session' => 'AM', 'status' => 'Absent', 'marked_at' => '2026-12-02 08:51:00'],
        ]);

        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertSuccessful();
        $this->artisan('visitorportal:people:sync', ['part' => 'attendance'])->assertSuccessful();

        $ada = Person::query()->where('external_id', 'S1')->firstOrFail();
        $this->assertSame('Ada', $ada->first_name);
        $this->assertSame('7', $ada->year_level);
        $this->assertSame($this->north->getKey(), $ada->site_id);
        $this->assertSame('Red House', PersonGroup::query()->sole()->name);
        $this->assertNull(Person::query()->where('external_id', 'S3')->first(), 'row without a first name skipped');

        $runs = PeopleSyncRun::query()->orderBy('id')->get();
        $this->assertSame(['synergetic_sql', 'synergetic_sql'], $runs->pluck('driver')->all());
        $this->assertSame(1, $runs[0]->counts['skipped']);

        $marks = PersonPresence::query()->with('person')->get()->mapWithKeys(fn (PersonPresence $row): array => [$row->person->external_id => $row->status]);
        $this->assertSame(['S1' => 'present', 'S2' => 'absent'], $marks->sortKeys()->all());
        $this->assertSame(0, $runs[1]->counts['other_days'], 'SIS times read in the SIS timezone');
    }

    public function test_a_view_prefix_is_put_before_each_view_name(): void
    {
        // Some SIS databases only allow new objects whose names start with a given prefix.
        $schema = Schema::connection(SqlViewStudentSource::CONNECTION);
        foreach (['vp_students', 'vp_groups', 'vp_attendance_today'] as $view) {
            $schema->rename($view, 'u'.$view);
        }
        DB::connection(SqlViewStudentSource::CONNECTION)->table('uvp_students')->insert(
            ['student_id' => 'S1', 'first_name' => 'Ada', 'preferred_name' => null, 'last_name' => 'Example', 'year_level' => 7, 'campus_code' => 'NTH', 'group_code' => 'NTH-7A', 'date_of_birth' => null],
        );
        DB::connection(SqlViewStudentSource::CONNECTION)->table('uvp_groups')->insert(
            ['group_code' => 'NTH-7A', 'campus_code' => 'NTH', 'group_name' => '7A', 'teacher_email' => null],
        );

        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertFailed();
        $this->assertSame(PeopleSyncRun::FAILED, PeopleSyncRun::query()->latest('id')->firstOrFail()->status, 'no prefix: vp_students is not there');

        config(['people.sis.view_prefix' => 'u']);
        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertSuccessful();
        $this->artisan('visitorportal:people:sync', ['part' => 'attendance'])->assertSuccessful();
        $this->assertSame('NTH-7A', PersonGroup::query()->sole()->code);
        $this->assertTrue(Person::query()->where('external_id', 'S1')->firstOrFail()->is_active);

        // Anything but letters, digits and _ is ignored rather than put into the SQL.
        config(['people.sis.view_prefix' => 'u; DROP TABLE x --']);
        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertFailed();
        $this->assertStringStartsWith('SIS_', (string) PeopleSyncRun::query()->latest('id')->firstOrFail()->error_code);
    }

    public function test_a_missing_view_fails_the_run_and_changes_nothing(): void
    {
        DB::connection(SqlViewStudentSource::CONNECTION)->table('vp_students')->insert(
            ['student_id' => 'S1', 'first_name' => 'Ada', 'preferred_name' => null, 'last_name' => 'Example', 'year_level' => 7, 'campus_code' => 'NTH', 'group_code' => null, 'date_of_birth' => null],
        );
        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertSuccessful();

        Schema::connection(SqlViewStudentSource::CONNECTION)->drop('vp_groups');
        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertFailed();

        $run = PeopleSyncRun::query()->latest('id')->firstOrFail();
        $this->assertSame(PeopleSyncRun::FAILED, $run->status);
        $this->assertStringStartsWith('SIS_', (string) $run->error_code);
        $this->assertTrue(Person::query()->where('external_id', 'S1')->firstOrFail()->is_active);
    }

    public function test_sql_server_errors_become_safe_codes(): void
    {
        $error = function (string $state, int $native): PDOException {
            $exception = new PDOException('message that could echo data');
            $exception->errorInfo = [$state, $native, 'driver message'];

            return $exception;
        };

        $this->assertSame('SIS_UNREACHABLE', SqlViewStudentSource::errorCode($error('08001', 0)));
        $this->assertSame('SIS_UNREACHABLE', SqlViewStudentSource::errorCode($error('HYT00', 0)));
        $this->assertSame('SIS_LOGIN_FAILED', SqlViewStudentSource::errorCode($error('28000', 18456)));
        $this->assertSame('SIS_VIEW_MISSING', SqlViewStudentSource::errorCode($error('42S02', 208)));
        $this->assertSame('SIS_COLUMN_MISSING', SqlViewStudentSource::errorCode($error('42S22', 207)));
        $this->assertSame('SIS_PERMISSION', SqlViewStudentSource::errorCode($error('42000', 229)));
        $this->assertSame('SIS_QUERY', SqlViewStudentSource::errorCode($error('42000', 102)));
        $this->assertSame('SIS_VIEW_MISSING', SqlViewStudentSource::errorCode(
            new QueryException('people_sis', 'select 1', [], $error('42S02', 208)),
        ));
        $certificate = new PDOException('SSL Provider: certificate verify failed');
        $certificate->errorInfo = ['08001', -1, ''];
        $this->assertSame('SIS_TLS_CERTIFICATE', SqlViewStudentSource::errorCode($certificate));
        $this->assertSame('SIS_UNREACHABLE', SqlViewStudentSource::errorCode(new LostConnectionException('Lost connection')));
        $this->assertSame('SIS_LOGIN_FAILED', SqlViewStudentSource::errorCode(new \RuntimeException('wrapped', 0, $error('28000', 18456))));
    }

    public function test_an_unconfigured_sql_server_connection_fails_with_a_clear_code(): void
    {
        config(['database.connections.'.SqlViewStudentSource::CONNECTION => ['driver' => 'sqlsrv', 'host' => '', 'database' => 'sis', 'prefix' => '']]);
        DB::purge(SqlViewStudentSource::CONNECTION);

        $this->artisan('visitorportal:people:sync', ['part' => 'students'])->assertFailed();

        $expected = extension_loaded('pdo_sqlsrv') ? 'SIS_NOT_CONFIGURED' : 'SIS_DRIVER_MISSING';
        $this->assertSame($expected, PeopleSyncRun::query()->latest('id')->value('error_code'));
    }
}
