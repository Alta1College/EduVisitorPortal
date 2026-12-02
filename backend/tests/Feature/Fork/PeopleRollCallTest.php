<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Tests\Feature\Fork;

use App\Emergency\Broadcast\EmergencyNotification;
use App\Emergency\Livewire\RollCallGroupPage;
use App\Emergency\Livewire\RollCallPage;
use App\Emergency\RollCall;
use App\Emergency\RollCallAccess;
use App\Emergency\RollCallEntry;
use App\Emergency\RollCalls;
use App\Models\Site;
use App\Models\User;
use App\People\Models\PeopleSyncRun;
use App\People\Models\Person;
use App\People\Models\PersonGroup;
use App\People\Models\PersonPresence;
use App\People\PeopleServiceProvider;
use App\People\RollCallPeople;
use App\Reports\ReportData;
use App\Reports\Reports;
use App\Settings\SettingsRepository;
use App\Support\ForkPermissions;
use App\Support\VisitorPortalPermissions;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PDOException;
use Tests\TestCase;

/**
 * PR 4: students and staff on roll calls, the board tabs, group and staff pages, printing and
 * the report. Made-up people only.
 */
class PeopleRollCallTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private Site $otherSite;

    private User $lead;

    private User $teacher;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Mail::fake();
        VisitorPortalPermissions::sync();
        config(['people.enabled' => true]);
        $this->travelTo(now()->setTime(10, 0));
        $this->today = now()->toDateString();

        $this->site = Site::factory()->create(['name' => 'North Campus', 'timezone' => config('app.timezone')]);
        $this->otherSite = Site::factory()->create(['name' => 'South Campus', 'timezone' => config('app.timezone')]);

        $this->lead = User::factory()->create(['site_id' => $this->site->getKey()]);
        $this->lead->assignRole('receptionist');

        $this->teacher = User::factory()->create(['site_id' => $this->site->getKey(), 'email' => 'teacher@example.test']);
        $this->teacher->assignRole(['user', ForkPermissions::ROLL_CALL_MARKER_ROLE]);

        PersonGroup::query()->create(['site_id' => $this->site->getKey(), 'code' => 'BLUE', 'name' => 'Blue 7', 'teacher_user_id' => $this->teacher->getKey()]);
        PersonGroup::query()->create(['site_id' => $this->site->getKey(), 'code' => 'RED', 'name' => 'Red 8']);

        $this->student('S1', 'Ann', 'BLUE');
        $this->student('S2', 'Bea', 'BLUE');
        $this->student('S3', 'Cal', 'RED');
        $this->student('S4', 'Dot', 'RED');
        $this->student('S9', 'Zed', 'GREEN', $this->otherSite);

        $this->staff('T1', 'Eve', PersonPresence::ROSTERED, '08:00', '16:00');
        $this->staff('T2', 'Fin', PersonPresence::ROSTERED, '12:00', '16:00'); // later shift
        $this->staff('T3', 'Gil', PersonPresence::RELIEF, '08:40', null);
        $this->staff('T4', 'Hal', PersonPresence::RELIEF, '07:30', '09:00'); // clocked out

        PeopleSyncRun::query()->create(['part' => PeopleSyncRun::ATTENDANCE, 'driver' => 'csv', 'status' => PeopleSyncRun::OK, 'started_at' => now()->setTime(9, 10), 'finished_at' => now()->setTime(9, 10)]);
        PeopleSyncRun::query()->create(['part' => PeopleSyncRun::STAFF_TODAY, 'driver' => 'csv', 'status' => PeopleSyncRun::OK, 'started_at' => now()->setTime(9, 0), 'finished_at' => now()->setTime(9, 0)]);
    }

    public function test_the_snapshot_adds_students_not_absent_and_staff_on_site_now(): void
    {
        $this->mark('S1', PersonPresence::PRESENT);
        $this->mark('S2', PersonPresence::ABSENT);
        $this->mark('S3', PersonPresence::LATE);

        $rollCall = $this->start();

        $students = $rollCall->entries()->where('person_type', RollCallEntry::TYPE_STUDENT)->get()->keyBy('first_name');
        $this->assertSame(['Ann', 'Cal', 'Dot'], $students->keys()->sort()->values()->all(), 'absent and other-site students left off');
        $this->assertSame('Blue 7', $students['Ann']->group_name);
        $this->assertSame('7', $students['Ann']->year_level);
        $this->assertSame(PersonPresence::LATE, $students['Cal']->presence);
        $this->assertSame(RollCallEntry::PRESENCE_UNMARKED, $students['Dot']->presence);

        $staff = $rollCall->entries()->where('person_type', RollCallEntry::TYPE_STAFF)->get()->keyBy('first_name');
        $this->assertSame(['Eve', 'Gil'], $staff->keys()->sort()->values()->all(), 'later shift and clocked-out relief left off');
        $this->assertSame(PersonPresence::RELIEF, $staff['Gil']->presence);

        $this->assertTrue($rollCall->attendance_marked);
        $this->assertSame('09:10', $rollCall->students_as_of->format('H:i'));
        $this->assertSame('09:00', $rollCall->staff_as_of->format('H:i'));

        $context = json_decode((string) DB::table('audit_events')->where('action', 'roll_call.started')->value('context'), true);
        $this->assertSame(3, $context['students']);
        $this->assertSame(2, $context['staff']);
    }

    public function test_before_any_roll_is_marked_every_enrolled_student_is_listed(): void
    {
        $rollCall = $this->start();

        $this->assertSame(4, $rollCall->entries()->where('person_type', RollCallEntry::TYPE_STUDENT)->count());
        $this->assertFalse($rollCall->attendance_marked);

        Livewire::actingAs($this->lead)->test(RollCallPage::class, ['rollCall' => $rollCall])
            ->assertSeeHtml('data-test="attendance-not-marked"')
            ->assertSee(__('Schüleranwesenheit Stand :time', ['time' => '09:10']));
    }

    public function test_nothing_is_added_while_the_feature_is_off(): void
    {
        config(['people.enabled' => false]);

        $rollCall = $this->start();

        $this->assertSame(0, $rollCall->entries()->count());
        $this->assertNull($rollCall->attendance_marked);

        Livewire::actingAs($this->lead)->test(RollCallPage::class, ['rollCall' => $rollCall])->assertDontSeeHtml('data-test="tabs"');
    }

    public function test_the_board_has_tabs_with_groups_and_staff(): void
    {
        $rollCall = $this->start();

        $board = Livewire::actingAs($this->lead)->test(RollCallPage::class, ['rollCall' => $rollCall])
            ->assertSeeHtml('data-test="tabs"')
            ->set('tab', RollCallEntry::TYPE_STUDENT)
            ->assertSee('Blue 7')
            ->assertSee('Red 8')
            ->assertSee(__(':done von :total erfasst', ['done' => 0, 'total' => 2]))
            ->assertDontSee('Ann');

        // Searching finds a student in any group.
        $board->set('search', 'cal')->assertSee('Cal')->assertDontSee('Ann');

        $board->set('search', '')->set('tab', RollCallEntry::TYPE_STAFF)->assertSee('Eve')->assertSee('Gil')->assertDontSee('Cal');

        $eve = $rollCall->entries()->where('first_name', 'Eve')->sole();
        $board->call('mark', $eve->getKey(), RollCallEntry::ACCOUNTED);
        $this->assertSame(RollCallEntry::ACCOUNTED, $eve->fresh()->status);
    }

    public function test_the_board_opens_on_the_first_tab_with_people(): void
    {
        $rollCall = $this->start();

        Livewire::actingAs($this->lead)->test(RollCallPage::class, ['rollCall' => $rollCall])
            ->assertSet('tab', RollCallEntry::TYPE_STUDENT)
            ->assertSee('Blue 7');
    }

    public function test_group_pages_keep_name_order_after_marking(): void
    {
        $rollCall = $this->start();
        $ann = $rollCall->entries()->where('first_name', 'Ann')->sole();

        Livewire::actingAs($this->teacher)->test(RollCallGroupPage::class, ['rollCall' => $rollCall, 'mode' => 'group', 'group' => 'BLUE'])
            ->call('mark', $ann->getKey(), RollCallEntry::ACCOUNTED)
            ->assertSeeInOrder(['Ann', 'Bea'])
            ->assertDontSee('Blue 7 ·');
    }

    public function test_teachers_mark_students_from_the_group_pages(): void
    {
        $rollCall = $this->start();

        $this->actingAs($this->teacher)->get(route('reception.roll-calls.mine'))->assertRedirect(route('reception.roll-calls.groups', $rollCall));
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.groups', $rollCall))->assertOk();
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.group', [$rollCall, RollCallGroupPage::routeKey('RED')]))->assertOk();
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.show', $rollCall))->assertForbidden();
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.staff', $rollCall))->assertForbidden();
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.print', $rollCall))->assertForbidden();

        Livewire::actingAs($this->teacher)->test(RollCallGroupPage::class, ['rollCall' => $rollCall])
            ->assertSeeHtml('data-test="my-groups"')
            ->assertDontSeeHtml('data-test="staff-link"');

        $ann = $rollCall->entries()->where('first_name', 'Ann')->sole();
        $cal = $rollCall->entries()->where('first_name', 'Cal')->sole();
        $eve = $rollCall->entries()->where('first_name', 'Eve')->sole();

        $page = Livewire::actingAs($this->teacher)->test(RollCallGroupPage::class, ['rollCall' => $rollCall, 'mode' => 'group', 'group' => 'BLUE'])
            ->assertSee('Ann')->assertSee('Bea')->assertDontSee('Cal')
            ->call('mark', $ann->getKey(), RollCallEntry::ACCOUNTED)
            ->assertSee(__(':done von :total erfasst', ['done' => 1, 'total' => 2]));
        $this->assertSame(RollCallEntry::ACCOUNTED, $ann->fresh()->status);
        $this->assertSame($this->teacher->getKey(), $ann->fresh()->status_changed_by_user_id);

        // Only entries of this page, and never staff.
        $page->call('mark', $cal->getKey(), RollCallEntry::ACCOUNTED)->assertNotFound();
        Livewire::actingAs($this->teacher)->test(RollCallGroupPage::class, ['rollCall' => $rollCall, 'mode' => 'group', 'group' => 'BLUE'])
            ->call('mark', $eve->getKey(), RollCallEntry::ACCOUNTED)->assertNotFound();
        $this->assertSame(RollCallEntry::UNACCOUNTED, $eve->fresh()->status);

        // A teacher at another site cannot open it.
        $elsewhere = User::factory()->create(['site_id' => $this->otherSite->getKey()]);
        $elsewhere->assignRole(['user', ForkPermissions::ROLL_CALL_MARKER_ROLE]);
        $this->actingAs($elsewhere)->get(route('reception.roll-calls.groups', $rollCall))->assertForbidden();

        // Without the marker role there is nothing to open.
        $host = User::factory()->create(['site_id' => $this->site->getKey()]);
        $host->assignRole('user');
        $this->actingAs($host)->get(route('reception.roll-calls.mine'))->assertForbidden();
        $this->actingAs($host)->get(route('reception.roll-calls.groups', $rollCall))->assertForbidden();
    }

    public function test_wardens_mark_the_staff(): void
    {
        $rollCall = $this->start();
        $eve = $rollCall->entries()->where('first_name', 'Eve')->sole();

        app(SettingsRepository::class)->saveSite($this->site, [RollCallAccess::WARDENS => 'someone@example.test, Teacher@Example.test'], null);

        $this->actingAs($this->teacher)->get(route('reception.roll-calls.staff', $rollCall))->assertOk();
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.print', [$rollCall, 'part' => 'staff']))->assertOk()->assertSee('Eve')->assertDontSee('Ann');

        Livewire::actingAs($this->teacher)->test(RollCallGroupPage::class, ['rollCall' => $rollCall])->assertSeeHtml('data-test="staff-link"');
        Livewire::actingAs($this->teacher)->test(RollCallGroupPage::class, ['rollCall' => $rollCall, 'mode' => 'staff'])
            ->assertSee('Eve')->assertDontSee('Ann')
            ->call('mark', $eve->getKey(), RollCallEntry::LEFT_SITE);

        $this->assertSame(RollCallEntry::LEFT_SITE, $eve->fresh()->status);
    }

    public function test_marks_survive_a_drill_turning_into_an_emergency(): void
    {
        $drill = $this->start();
        $ann = $drill->entries()->where('first_name', 'Ann')->sole();
        app(RollCalls::class)->mark($ann, RollCallEntry::ACCOUNTED, $this->teacher);

        $emergency = app(RollCalls::class)->escalate($drill, $this->lead);

        $this->assertSame(RollCall::KIND_EMERGENCY, $emergency->kind);
        $this->assertSame(RollCallEntry::ACCOUNTED, $emergency->entries()->where('first_name', 'Ann')->sole()->status);
        $this->assertSame(RollCallEntry::UNACCOUNTED, $emergency->entries()->where('first_name', 'Bea')->sole()->status);
        $this->assertSame(6, $emergency->entries()->count(), 'no duplicates');

        // Students and staff are never sent the visitors' emergency messages.
        $this->assertSame(0, EmergencyNotification::query()->count());
    }

    public function test_printing_has_a_page_per_group_and_the_staff(): void
    {
        $rollCall = $this->start();

        $this->actingAs($this->lead)->get(route('reception.roll-calls.print', $rollCall))->assertOk()
            ->assertSee('Blue 7 (2)')->assertSee('Red 8 (2)')->assertSee(__('Personal').' (2)')->assertSee('Ann');

        $this->actingAs($this->teacher)->get(route('reception.roll-calls.print', [$rollCall, 'group' => RollCallGroupPage::routeKey('RED')]))->assertOk()
            ->assertSee('Cal')->assertDontSee('Ann')->assertDontSee('Eve');
    }

    public function test_the_report_has_students_and_staff_as_counts_only(): void
    {
        $rollCall = $this->start();
        app(RollCalls::class)->mark($rollCall->entries()->where('first_name', 'Ann')->sole(), RollCallEntry::ACCOUNTED, $this->lead);

        $data = app(ReportData::class)->rollCall($rollCall);

        $this->assertSame([], $data['entries'], 'no student or staff names');
        $this->assertSame(1, $data['people'][RollCallEntry::TYPE_STUDENT][RollCallEntry::ACCOUNTED]);
        $this->assertSame(2, array_sum($data['people'][RollCallEntry::TYPE_STAFF]));
        $this->assertSame(0, array_sum($data['counts']), 'the headline counts are the visitors only');

        $html = app(Reports::class)->rollCall($rollCall)->render();
        $this->assertStringNotContainsString('Ann', $html);
        $this->assertStringContainsString(__('Schüler'), $html);
        $this->assertStringContainsString(e(__('Besuchende auf der Liste')), $html);
    }

    public function test_marker_groups_are_added_to_the_sign_in_role_mapping(): void
    {
        config(['people.marker_group_ids' => ' 11111111-aaaa-4bbb-8ccc-000000000001 ,22222222-aaaa-4bbb-8ccc-000000000002,VisitorPortal-Admins']);

        (new PeopleServiceProvider($this->app))->register();

        $mapping = config('sso.oidc.role_mapping');
        $this->assertSame(ForkPermissions::ROLL_CALL_MARKER_ROLE, $mapping['11111111-aaaa-4bbb-8ccc-000000000001']);
        $this->assertSame(ForkPermissions::ROLL_CALL_MARKER_ROLE, $mapping['22222222-aaaa-4bbb-8ccc-000000000002']);
        $this->assertSame('admin', $mapping['VisitorPortal-Admins'], 'a group with a role keeps it');
    }

    public function test_any_group_code_opens_and_prints_and_none_collides_with_no_group(): void
    {
        PersonGroup::query()->create(['site_id' => $this->site->getKey(), 'code' => '7 RÖT/2', 'name' => 'Seven']);
        PersonGroup::query()->create(['site_id' => $this->site->getKey(), 'code' => '_none', 'name' => 'Odd code']);
        PersonGroup::query()->create(['site_id' => $this->site->getKey(), 'code' => 'RED2', 'name' => 'Red 8']); // same name as RED
        $this->student('S5', 'Ivy', '7 RÖT/2');
        $this->student('S6', 'Joskel', '_none');
        $this->student('S7', 'Kit', 'RED2');
        $this->student('S8', 'Lumbra', 'BLUE');
        Person::query()->where('external_id', 'S8')->update(['group_code' => null]);

        $rollCall = $this->start();

        $this->actingAs($this->teacher)->get(route('reception.roll-calls.groups', $rollCall))->assertOk()
            ->assertSeeHtml(e(route('reception.roll-calls.group', [$rollCall, RollCallGroupPage::routeKey('7 RÖT/2')])));
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.group', [$rollCall, RollCallGroupPage::routeKey('7 RÖT/2')]))->assertOk()
            ->assertSee('Seven')->assertSee('Ivy')->assertDontSee('Ann');
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.print', [$rollCall, 'group' => RollCallGroupPage::routeKey('7 RÖT/2')]))->assertOk()
            ->assertSee('Ivy')->assertDontSee('Ann');

        // A real group coded "_none" and the students without a group stay apart.
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.group', [$rollCall, RollCallGroupPage::routeKey('_none')]))->assertOk()
            ->assertSee('Joskel')->assertDontSee('Lumbra');
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.group', [$rollCall, RollCallGroupPage::NO_GROUP]))->assertOk()
            ->assertSee('Lumbra')->assertDontSee('Joskel');

        $this->actingAs($this->teacher)->get('/reception/roll-calls/'.$rollCall->getKey().'/groups/RED')->assertNotFound();
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.print', [$rollCall, 'group' => 'abc']))->assertNotFound();

        // The lead's printout keeps two groups with the same name apart.
        $this->actingAs($this->lead)->get(route('reception.roll-calls.print', $rollCall))->assertOk()
            ->assertSee('Red 8 (2)')->assertSee('Red 8 (1)');
    }

    public function test_a_failing_people_snapshot_still_starts_the_roll_call_with_visitors(): void
    {
        Exceptions::fake();
        Log::spy();
        $this->app->instance(RollCallPeople::class, new class extends RollCallPeople
        {
            public function snapshot(Site $site, ?CarbonInterface $now = null): array
            {
                throw new QueryException('mariadb', 'insert into roll_call_entries (first_name) values (?)', ['Secretname'], new PDOException('Data too long'));
            }
        });

        $rollCall = app(RollCalls::class)->start($this->site, $this->lead, RollCall::KIND_EMERGENCY);

        $this->assertTrue($rollCall->fresh()->people_failed);
        $this->assertSame(0, $rollCall->entries()->where('person_type', '!=', RollCallEntry::TYPE_VISITOR)->count());
        Exceptions::assertNothingReported(); // the exception message would carry the names
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['exception'] === QueryException::class
            && ! str_contains(json_encode($context), 'Secretname'));

        $context = json_decode((string) DB::table('audit_events')->where('action', 'roll_call.started')->value('context'), true);
        $this->assertTrue($context['people_failed']);

        Livewire::actingAs($this->lead)->test(RollCallPage::class, ['rollCall' => $rollCall])->assertSeeHtml('data-test="people-failed"');
        $this->actingAs($this->teacher)->get(route('reception.roll-calls.groups', $rollCall))->assertOk()->assertSeeHtml('data-test="people-failed"');
    }

    private function start(): RollCall
    {
        return app(RollCalls::class)->start($this->site, $this->lead, RollCall::KIND_DRILL);
    }

    private function student(string $id, string $first, string $group, ?Site $site = null): void
    {
        Person::query()->create([
            'type' => Person::STUDENT, 'external_id' => $id, 'site_id' => ($site ?? $this->site)->getKey(),
            'first_name' => $first, 'last_name' => 'Example', 'group_code' => $group, 'year_level' => '7',
            'is_active' => true, 'synced_at' => now(),
        ]);
    }

    private function staff(string $id, string $first, string $status, string $start, ?string $end): void
    {
        $person = Person::query()->create([
            'type' => Person::STAFF, 'external_id' => $id, 'first_name' => $first, 'last_name' => 'Sample',
            'is_active' => true, 'synced_at' => now(),
        ]);

        PersonPresence::query()->create([
            'person_id' => $person->getKey(), 'site_id' => $this->site->getKey(), 'date' => $this->today, 'status' => $status,
            'starts_at' => now()->setTimeFromTimeString($start), 'ends_at' => $end !== null ? now()->setTimeFromTimeString($end) : null,
            'as_of' => now(),
        ]);
    }

    private function mark(string $id, string $status): void
    {
        $person = Person::query()->where('external_id', $id)->sole();

        PersonPresence::query()->create([
            'person_id' => $person->getKey(), 'site_id' => $person->site_id, 'date' => $this->today, 'status' => $status,
            'session' => 'AM', 'as_of' => now(),
        ]);
    }
}
