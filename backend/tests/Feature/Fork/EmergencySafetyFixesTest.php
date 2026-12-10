<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Tests\Feature\Fork;

use App\Audit\AuditEvent;
use App\Emergency\AutoSignOut;
use App\Emergency\Broadcast\BroadcastRun;
use App\Emergency\Broadcast\EmergencyBroadcast;
use App\Emergency\Broadcast\EmergencyBroadcastMail;
use App\Emergency\Broadcast\EmergencyNotification;
use App\Emergency\Broadcast\SendEmergencyBroadcast;
use App\Emergency\Broadcast\SendEmergencyEmail;
use App\Emergency\Livewire\RollCallPage;
use App\Emergency\RollCall;
use App\Emergency\RollCallEnded;
use App\Emergency\RollCallEntry;
use App\Emergency\RollCalls;
use App\Models\Site;
use App\Models\User;
use App\PublicVisit\Channel;
use App\PublicVisit\Commands\ArrivalRequest;
use App\PublicVisit\Commands\ArrivalResult;
use App\PublicVisit\Commands\RegisterArrival;
use App\Reports\ReportData;
use App\Settings\SettingsRepository;
use App\Support\VisitorPortalPermissions;
use App\VisitorWorkflow\Models\VisitorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Emergency safety fixes: issue #14 (drill messages after escalation) and issue #15 (roll call
 * and broadcast follow-ups).
 */
class EmergencySafetyFixesTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private VisitorType $type;

    private User $warden;

    /** @var list<string> SMS bodies sent to the provider, in order */
    private array $smsBodies = [];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Mail::fake();
        VisitorPortalPermissions::sync();

        config([
            'app.locale' => 'en',
            'emergency.sms_enabled' => true,
            'emergency.email_enabled' => true,
            'messageport.access_token' => 'test-access-token',
            'messageport.token_id' => 'test-token-id',
            'messageport.sender_id' => 'TestSender',
            'messageport.webhook_secret' => 'test-webhook-secret',
            'messageport.base_url' => 'https://app.messageport.com.au/api',
            'messageport.dry_run' => false,
        ]);

        $this->site = Site::factory()->create(['name' => 'North Campus', 'timezone' => config('app.timezone')]);
        $reception = User::factory()->create(['site_id' => $this->site->getKey(), 'is_active' => true]);
        app(SettingsRepository::class)->saveSite($this->site, ['organisation.reception_host_user_id' => $reception->getKey()], null);

        $this->type = VisitorType::query()->create(['name' => 'Contractor', 'slug' => 'contractor', 'host_requirement' => VisitorType::HOST_NONE]);
        $this->warden = User::factory()->create(['site_id' => $this->site->getKey()]);
        $this->warden->assignRole('receptionist');
    }

    private function arrive(string $first, ?string $phone, ?string $email = null, ?Site $site = null): ArrivalResult
    {
        $result = app(RegisterArrival::class)->handle(new ArrivalRequest(
            site: $site ?? $this->site,
            channel: Channel::Kiosk,
            submissionKey: (string) Str::uuid(),
            visitorType: $this->type,
            details: ['first_name' => $first, 'name' => 'Visitor', 'company' => 'Acme'],
            hostToken: null,
            answers: [],
            acceptedPolicyVersionIds: [],
        ));
        DB::table('visitors')->where('id', $result->visitorId)->update(['phone' => $phone, 'email' => $email]);

        return $result;
    }

    /**
     * The provider answers each request in turn with the next status (200 accepts everything);
     * the last one repeats. Every body sent is recorded.
     *
     * @param  list<int>  $statuses
     */
    private function provider(array $statuses = [200]): void
    {
        Http::fake(['app.messageport.com.au/*' => function (Request $request) use (&$statuses) {
            $status = count($statuses) > 1 ? array_shift($statuses) : $statuses[0];

            foreach ($request->data()['messages'] as $message) {
                $this->smsBodies[] = $message['body'];
            }

            if ($status !== 200) {
                return Http::response(['message' => 'Service unavailable'], $status);
            }

            return Http::response(['data' => ['messages' => collect($request->data()['messages'])
                ->map(fn (array $m): array => ['status' => 'VALID', 'to' => ltrim($m['to'], '+'), 'reference' => $m['reference']])->all(), 'errors' => []]]);
        }]);
    }

    private function start(string $kind, bool $sendDrillMessages = false): RollCall
    {
        return app(RollCalls::class)->start($this->site, $this->warden, $kind, $sendDrillMessages);
    }

    private function drillTextsSent(): int
    {
        return count(array_filter($this->smsBodies, fn (string $body): bool => str_starts_with($body, 'DRILL')));
    }

    // Issue #14 ----------------------------------------------------------------------------

    public function test_a_retried_drill_job_sends_nothing_after_a_real_emergency_replaced_the_drill(): void
    {
        Queue::fake();
        $this->provider([503, 200]);
        $this->arrive('Ada', '0412345678', 'ada@example.org');
        $drill = $this->start(RollCall::KIND_DRILL, sendDrillMessages: true);

        // The drill's first try hits a provider outage: the drill text and e-mail are still pending.
        $this->assertSame(BroadcastRun::Retry, app(EmergencyBroadcast::class)->send($drill->id));
        $this->assertSame(1, $this->drillTextsSent());
        $drillRows = EmergencyNotification::query()->where('roll_call_id', $drill->id)->get();
        $this->assertSame(['pending', 'pending'], $drillRows->pluck('status')->all());

        // A warden escalates. The emergency text goes out.
        $emergency = $this->start(RollCall::KIND_EMERGENCY);
        app(EmergencyBroadcast::class)->send($emergency->id);
        $this->assertStringStartsWith('EMERGENCY', end($this->smsBodies));

        // The drill job's retry comes round: no "not a real emergency" text, no drill e-mail.
        $this->assertSame(BroadcastRun::Done, app(EmergencyBroadcast::class)->send($drill->id));
        foreach ($drillRows as $row) {
            (new SendEmergencyEmail($row->id))->handle();
        }

        $this->assertSame(1, $this->drillTextsSent(), 'only the try before the escalation');
        Mail::assertNotSent(EmergencyBroadcastMail::class, fn (EmergencyBroadcastMail $mail): bool => $mail->drill);
        $this->assertSame([[EmergencyNotification::CANCELLED, EmergencyNotification::ESCALATED]],
            EmergencyNotification::query()->where('roll_call_id', $drill->id)->get()->map(fn ($row): array => [$row->status, $row->error_code])->unique()->values()->all());
        $this->assertSame(2, AuditEvent::query()->where('action', 'roll_call.escalated')->sole()->context['drill_messages_cancelled']);

        // The ended drill's board says why, and shows no "sending".
        Livewire::actingAs($this->warden)->test(RollCallPage::class, ['rollCall' => $drill->fresh()])
            ->assertSee(trans_choice(':count Nachricht nicht gesendet, weil die Anwesenheitskontrolle beendet wurde|:count Nachrichten nicht gesendet, weil die Anwesenheitskontrolle beendet wurde', 2, ['count' => 2]))
            ->assertSee(__('SMS nicht gesendet'))
            ->assertDontSee(__('SMS wird gesendet'));
    }

    public function test_a_drill_job_that_had_not_run_yet_sends_nothing_after_escalation(): void
    {
        Queue::fake();
        $this->provider();
        $this->arrive('Ada', '0412345678', 'ada@example.org');
        $drill = $this->start(RollCall::KIND_DRILL, sendDrillMessages: true);
        $this->start(RollCall::KIND_EMERGENCY);

        $this->assertSame(BroadcastRun::Done, app(EmergencyBroadcast::class)->send($drill->id));

        $this->assertSame(0, $this->drillTextsSent());
        $this->assertSame(0, EmergencyNotification::query()->where('roll_call_id', $drill->id)->count());
        Livewire::actingAs($this->warden)->test(RollCallPage::class, ['rollCall' => $drill->fresh()])
            ->assertDontSee(__('Nachrichten werden gesendet …'));
    }

    public function test_an_ended_emergency_sends_nothing_more_after_the_all_clear(): void
    {
        Queue::fake();
        $this->provider([503]);
        $this->arrive('Ada', '0412345678', 'ada@example.org');
        $emergency = $this->start(RollCall::KIND_EMERGENCY);
        $this->assertSame(BroadcastRun::Retry, app(EmergencyBroadcast::class)->send($emergency->id));
        $sent = count($this->smsBodies);

        app(RollCalls::class)->end($emergency, $this->warden);
        $email = EmergencyNotification::query()->where('roll_call_id', $emergency->id)->where('channel', 'email')->sole();

        $this->assertSame(BroadcastRun::Done, app(EmergencyBroadcast::class)->send($emergency->id));
        (new SendEmergencyEmail($email->id))->handle();

        $this->assertCount($sent, $this->smsBodies);
        Mail::assertNothingSent();
        $this->assertSame([EmergencyNotification::CANCELLED], EmergencyNotification::query()->where('roll_call_id', $emergency->id)->pluck('status')->unique()->values()->all());

        // The roll-call record counts them as neither sent nor failed.
        $counts = (fn (): array => $this->messageCounts([$emergency->id]))->call(app(ReportData::class));
        $this->assertSame(['sms_delivered' => 0, 'sms_failed' => 0, 'sms_pending' => 0, 'no_mobile' => 0, 'email_sent' => 0, 'email_failed' => 0], $counts[$emergency->id]);
    }

    // Issue #15.1 --------------------------------------------------------------------------

    public function test_a_mark_that_arrives_after_escalation_is_refused_not_lost(): void
    {
        $ada = $this->arrive('Ada', null);
        $drill = $this->start(RollCall::KIND_DRILL);
        $roll = app(RollCalls::class);

        // Ada was marked here, then a warden corrects it back to "unaccounted". The emergency gets
        // the correction, not the earlier mark.
        $entry = $drill->entries()->where('visitor_id', $ada->visitorId)->sole();
        $roll->mark($entry, RollCallEntry::ACCOUNTED, $this->warden);
        $roll->mark($entry->fresh(), RollCallEntry::UNACCOUNTED, $this->warden);

        // Another warden's page still holds the drill as open; escalation happens in between.
        $stale = $drill->entries()->where('visitor_id', $ada->visitorId)->sole();
        $stale->setRelation('rollCall', $drill);
        $emergency = $this->start(RollCall::KIND_EMERGENCY);

        $this->assertSame(RollCallEntry::UNACCOUNTED, $emergency->entries()->where('visitor_id', $ada->visitorId)->sole()->status);

        try {
            $roll->mark($stale, RollCallEntry::ACCOUNTED, $this->warden);
            $this->fail('A mark on the ended drill must be refused.');
        } catch (RollCallEnded) {
        }

        $this->expectException(RollCallEnded::class);
        $roll->addManual($drill, 'Zoe Found', null, $this->warden);
    }

    public function test_a_mark_uses_the_status_as_it_is_now_not_as_the_page_loaded_it(): void
    {
        $ada = $this->arrive('Ada', null);
        $rollCall = $this->start(RollCall::KIND_EMERGENCY);
        $loaded = $rollCall->entries()->where('visitor_id', $ada->visitorId)->sole();

        app(RollCalls::class)->mark($rollCall->entries()->whereKey($loaded->id)->sole(), RollCallEntry::ACCOUNTED, $this->warden);
        // Second warden, same mark, from a page loaded before the first one: nothing changes.
        app(RollCalls::class)->mark($loaded, RollCallEntry::ACCOUNTED, $this->warden);

        $this->assertSame(1, AuditEvent::query()->where('action', 'roll_call.marked')->count());
    }

    public function test_escalating_a_drill_that_was_just_ended_starts_a_fresh_emergency(): void
    {
        $this->arrive('Ada', null);
        $drill = $this->start(RollCall::KIND_DRILL);
        // One warden ends the drill as another presses "Real emergency" on the same board.
        app(RollCalls::class)->end($drill, $this->warden);

        $emergency = app(RollCalls::class)->escalate($drill, $this->warden);

        $this->assertSame(RollCall::KIND_EMERGENCY, $emergency->kind);
        $this->assertTrue($emergency->isOpen());
        $this->assertSame(1, AuditEvent::query()->where('action', 'roll_call.ended')->count(), 'the drill is ended once');
        $this->assertSame(0, AuditEvent::query()->where('action', 'roll_call.escalated')->count());
    }

    // Issue #15.2 --------------------------------------------------------------------------

    public function test_auto_sign_out_skips_a_site_it_cannot_handle_and_goes_on_with_the_others(): void
    {
        // Created first, so it comes first in the loop.
        Site::query()->whereKey($this->site->id)->update(['timezone' => 'Not/AZone']);
        $good = Site::factory()->create(['name' => 'Central Office', 'timezone' => config('app.timezone')]);
        $reception = User::factory()->create(['site_id' => $good->getKey(), 'is_active' => true]);
        app(SettingsRepository::class)->saveSite($good, ['organisation.reception_host_user_id' => $reception->getKey()], null);
        app(SettingsRepository::class)->saveOrganisation(['organisation.visitor_experience.auto_sign_out_time' => '18:00'], null);
        $this->travelTo(now()->setTime(10, 0));
        $ada = $this->arrive('Ada', null, site: $good);
        $this->travelTo(now()->setTime(19, 0));

        $this->assertSame(1, app(AutoSignOut::class)->run());
        $this->assertSame('auto', DB::table('visit_visitor')->where('visit_id', $ada->visitId)->value('checked_out_via'));
    }

    public function test_auto_sign_out_signs_nobody_out_while_a_roll_call_is_open(): void
    {
        app(SettingsRepository::class)->saveOrganisation(['organisation.visitor_experience.auto_sign_out_time' => '18:00'], null);
        $this->travelTo(now()->setTime(10, 0));
        $ada = $this->arrive('Ada', null);
        $this->start(RollCall::KIND_DRILL);
        $this->travelTo(now()->setTime(19, 0));

        $this->assertSame(0, app(AutoSignOut::class)->runForSite($this->site));
        $this->assertNull(DB::table('visit_visitor')->where('visit_id', $ada->visitId)->value('checked_out_at'));
    }

    // Issue #15.3 --------------------------------------------------------------------------

    public function test_the_board_says_when_nobody_could_be_messaged_instead_of_sending_for_ever(): void
    {
        $this->provider();
        $this->arrive('Ada', null); // no mobile, no e-mail
        config(['emergency.sms_enabled' => false]);

        Queue::fake();
        $rollCall = $this->start(RollCall::KIND_EMERGENCY);
        Livewire::actingAs($this->warden)->test(RollCallPage::class, ['rollCall' => $rollCall])
            ->assertSee(__('Nachrichten werden gesendet …'));

        app(EmergencyBroadcast::class)->send($rollCall->id);

        Livewire::actingAs($this->warden)->test(RollCallPage::class, ['rollCall' => $rollCall->fresh()])
            ->assertDontSee(__('Nachrichten werden gesendet …'))
            ->assertSee(__('Keine Notfallnachrichten gesendet: niemand auf der Liste hat eine Handynummer oder E-Mail-Adresse. Nur Besucher erhalten Nachrichten.'));
        $this->assertSame(['kind' => 'emergency', 'sms_accepted' => 0, 'sms_failed' => 0, 'sms_no_mobile' => 0, 'emails' => 0, 'dry_run' => false],
            AuditEvent::query()->where('action', 'roll_call.broadcast')->sole()->context);
    }

    // Issue #15.4 --------------------------------------------------------------------------

    public function test_an_email_whose_job_could_not_run_is_recorded_as_failed_not_pending(): void
    {
        config(['emergency.sms_enabled' => false]);
        Queue::fake();
        $this->arrive('Ada', null, 'ada@example.org');
        $rollCall = $this->start(RollCall::KIND_EMERGENCY);
        app(EmergencyBroadcast::class)->send($rollCall->id);
        $row = EmergencyNotification::query()->where('roll_call_id', $rollCall->id)->sole();

        (new SendEmergencyEmail($row->id))->failed(new RuntimeException('worker stopped'));

        $this->assertSame([EmergencyNotification::FAILED, 'ERROR'], [$row->fresh()->status, $row->fresh()->error_code]);
        $this->assertSame(3, (new SendEmergencyEmail($row->id))->tries);
    }

    // Issue #15.5 --------------------------------------------------------------------------

    public function test_a_broadcast_job_that_finds_the_lock_held_sends_and_fails_nothing(): void
    {
        Queue::fake();
        $this->provider();
        $ada = $this->arrive('Ada', '0412345678');
        $rollCall = $this->start(RollCall::KIND_EMERGENCY);
        app(EmergencyBroadcast::class)->send($rollCall->id); // rows exist and are accepted
        EmergencyNotification::query()->where('visitor_id', $ada->visitorId)->update(['status' => EmergencyNotification::PENDING]);

        $lock = Cache::lock('emergency-broadcast:'.$rollCall->id, 60);
        $this->assertTrue($lock->get());
        $this->assertSame(BroadcastRun::Busy, app(EmergencyBroadcast::class)->send($rollCall->id));
        (new SendEmergencyBroadcast($rollCall->id))->handle(app(EmergencyBroadcast::class));

        // Out of tries while another worker holds the lock: its texts are not marked failed.
        $this->assertSame(EmergencyNotification::PENDING, EmergencyNotification::query()->where('visitor_id', $ada->visitorId)->value('status'));
        $lock->release();
    }

    // Issue #15.6 --------------------------------------------------------------------------

    public function test_a_read_timeout_is_tried_once_more_then_recorded_as_failed(): void
    {
        config(['emergency.email_enabled' => false]);
        Queue::fake();
        $calls = 0;
        Http::fake(['app.messageport.com.au/*' => function (Request $request) use (&$calls) {
            $calls++;

            return Http::failedConnection('cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received')($request);
        }]);
        $ada = $this->arrive('Ada', '0412345678');
        $rollCall = $this->start(RollCall::KIND_EMERGENCY);
        $row = fn () => EmergencyNotification::query()->where('visitor_id', $ada->visitorId)->sole();

        $this->assertSame(BroadcastRun::Retry, app(EmergencyBroadcast::class)->send($rollCall->id));
        $this->assertSame([EmergencyNotification::PENDING, EmergencyNotification::READ_TIMEOUT], [$row()->status, $row()->error_code]);

        $this->assertSame(BroadcastRun::Done, app(EmergencyBroadcast::class)->send($rollCall->id));
        $this->assertSame([EmergencyNotification::FAILED, EmergencyNotification::READ_TIMEOUT], [$row()->status, $row()->error_code]);
        $this->assertSame(2, $calls);
    }

    public function test_a_retry_that_only_waits_again_writes_no_further_audit_event(): void
    {
        config(['emergency.email_enabled' => false]);
        Queue::fake();
        $this->provider([503]);
        $this->arrive('Ada', '0412345678');
        $rollCall = $this->start(RollCall::KIND_EMERGENCY);

        app(EmergencyBroadcast::class)->send($rollCall->id);
        app(EmergencyBroadcast::class)->send($rollCall->id);
        app(EmergencyBroadcast::class)->send($rollCall->id);

        $this->assertSame(1, AuditEvent::query()->where('action', 'roll_call.broadcast')->count());
    }
}
