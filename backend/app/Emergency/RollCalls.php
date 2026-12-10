<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Emergency;

use App\Audit\AuditLogger;
use App\Emergency\Broadcast\EmergencyBroadcast;
use App\Emergency\Broadcast\EmergencyNotification;
use App\Models\Site;
use App\Models\User;
use App\People\RollCallPeople;
use App\Reports\SendRollCallReport;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDOException;
use Throwable;

/**
 * Starting, running and ending roll calls. Every step is audited with who did it.
 */
class RollCalls
{
    public function __construct(
        private readonly OnSiteRegister $register,
        private readonly AuditLogger $audit,
        private readonly EmergencyBroadcast $broadcast,
        private readonly RollCallPeople $people,
    ) {}

    public function openFor(int $siteId): ?RollCall
    {
        return RollCall::query()->where('site_id', $siteId)->whereNull('ended_at')->latest('started_at')->first();
    }

    /**
     * Snapshot everyone on site now. If a roll call is already open at the site, that one is
     * returned instead (two wardens pressing at once must not split the list), except that a
     * real emergency started while a drill is open replaces the drill (see escalate()).
     *
     * A real emergency always messages everyone on the list (when emergency messages are
     * switched on); a drill only with $sendDrillMessages. Messages are queued after commit and
     * can never stop the roll call from starting.
     */
    public function start(Site $site, User $user, string $kind, bool $sendDrillMessages = false): RollCall
    {
        if (! array_key_exists($kind, RollCall::kinds())) {
            throw new InvalidArgumentException('Unknown roll call kind.');
        }

        return DB::transaction(function () use ($site, $user, $kind, $sendDrillMessages): RollCall {
            // Serialise starts per site.
            Site::query()->whereKey($site->getKey())->lockForUpdate()->first();

            if ($open = $this->openFor($site->getKey())) {
                return $kind === RollCall::KIND_EMERGENCY && $open->kind === RollCall::KIND_DRILL
                    ? $this->escalateLocked($open, $site, $user)
                    : $open;
            }

            return $this->create($site, $user, $kind, $sendDrillMessages);
        });
    }

    /**
     * A real emergency while a drill is still open: the drill ends and an emergency roll call
     * starts in its place, with a fresh list of everyone on site, the marks wardens already made
     * in the drill, and the emergency messages (exactly once). If the open roll call is already
     * an emergency (another warden was quicker), that one is returned.
     */
    public function escalate(RollCall $drill, User $user): RollCall
    {
        return DB::transaction(function () use ($drill, $user): RollCall {
            $site = Site::query()->whereKey($drill->site_id)->lockForUpdate()->firstOrFail();
            $open = $this->openFor($site->getKey());

            if ($open === null) {
                return $this->create($site, $user, RollCall::KIND_EMERGENCY, false);
            }

            return $open->kind === RollCall::KIND_DRILL ? $this->escalateLocked($open, $site, $user) : $open;
        });
    }

    /**
     * Call inside a transaction holding the site lock.
     */
    private function escalateLocked(RollCall $drill, Site $site, User $user): RollCall
    {
        // Lock the drill: a mark, an addition or an end() in flight finishes first, and none can
        // land on the drill after its marks are copied (issue #15.1, see lockOpen()).
        $drill = RollCall::query()->whereKey($drill->getKey())->lockForUpdate()->firstOrFail();

        if (! $drill->isOpen()) {
            // Ended by a warden a moment ago: the emergency starts on its own.
            return $this->create($site, $user, RollCall::KIND_EMERGENCY, false);
        }

        $drill->forceFill(['ended_at' => now(), 'ended_by_user_id' => $user->getKey()])->save();
        $this->audit->record('roll_call.ended', subject: $drill, site: $site, context: $drill->counts(), actorUserId: $user->getKey());

        // Drill texts and e-mails not sent yet never go: "not a real emergency" must not arrive
        // after the real alert (issue #14). A drill job still queued or retrying finds the drill
        // ended and sends nothing (EmergencyBroadcast::send).
        $cancelled = EmergencyNotification::cancelPending((int) $drill->getKey(), EmergencyNotification::ESCALATED);

        $rollCall = $this->create($site, $user, RollCall::KIND_EMERGENCY, false, $drill);
        $kept = 0;

        // Visitors by visit, students and staff by person (fork: people sources).
        $entries = $rollCall->entries()->where(fn ($q) => $q->whereNotNull('visit_id')->orWhereNotNull('person_id'))->get()
            ->keyBy(fn (RollCallEntry $entry): string => (string) $entry->matchKey());

        // A locking read: it sees the latest committed marks, not the transaction's first snapshot.
        foreach ($drill->entries()->orderBy('id')->lockForUpdate()->get() as $old) {
            if ($old->source === RollCallEntry::SOURCE_MANUAL) {
                $copy = $rollCall->entries()->create($old->only(['source', 'first_name', 'last_name', 'company', 'status']));
                $copy->forceFill($old->only(['status_changed_at', 'status_changed_by_user_id']))->save();
                $kept++;

                continue;
            }

            $key = $old->matchKey();
            $new = $key !== null ? $entries->get($key) : null;

            if ($new !== null && $old->status !== RollCallEntry::UNACCOUNTED) {
                $new->forceFill($old->only(['status', 'status_changed_at', 'status_changed_by_user_id']))->save();
                $kept++;
            }
        }

        // No drill report is sent: the emergency's report covers it, and the audit log keeps the drill.
        $this->audit->record('roll_call.escalated', subject: $drill, site: $site, context: [
            'emergency_roll_call_id' => $rollCall->getKey(),
            'marks_kept' => $kept,
            'drill_messages_cancelled' => $cancelled,
        ], actorUserId: $user->getKey());

        return $rollCall;
    }

    /**
     * Call inside a transaction holding the site lock.
     */
    private function create(Site $site, User $user, string $kind, bool $sendDrillMessages, ?RollCall $escalatedFrom = null): RollCall
    {
        $rollCall = RollCall::query()->create([
            'site_id' => $site->getKey(),
            'kind' => $kind,
            'started_at' => now(),
            'started_by_user_id' => $user->getKey(),
        ]);

        $people = $this->register->people($site);

        foreach ($people as $person) {
            $this->addPerson($rollCall, $person, RollCallEntry::SOURCE_SNAPSHOT);
        }

        $schoolPeople = $this->addSchoolPeople($rollCall, $site);

        $messages = ($kind === RollCall::KIND_EMERGENCY || $sendDrillMessages) && $this->broadcast->request($rollCall);

        $context = ['kind' => $kind, 'people' => count($people), 'messages' => $messages, ...$schoolPeople];

        if ($escalatedFrom !== null) {
            $context['escalated_from'] = $escalatedFrom->getKey();
        }

        $this->audit->record('roll_call.started', subject: $rollCall, site: $site, context: $context, actorUserId: $user->getKey());

        return $rollCall;
    }

    /**
     * People signed in at the site since the roll call started (not on the list yet).
     *
     * @return list<array<string, mixed>>
     */
    public function lateArrivals(RollCall $rollCall): array
    {
        $listed = $rollCall->entries()->whereNotNull('visit_id')->get(['visit_id', 'visitor_id'])
            ->map(fn (RollCallEntry $e): string => $e->visit_id.'|'.$e->visitor_id)->all();

        return array_values(array_filter(
            $this->register->people($rollCall->site),
            fn (array $person): bool => ! in_array($person['visit_id'].'|'.$person['visitor_id'], $listed, true),
        ));
    }

    /**
     * @throws RollCallEnded when the roll call ended meanwhile (e.g. a real emergency replaced the drill)
     */
    public function addLate(RollCall $rollCall, int $visitId, int $visitorId, User $user): ?RollCallEntry
    {
        return DB::transaction(function () use ($rollCall, $visitId, $visitorId, $user): ?RollCallEntry {
            $rollCall = $this->lockOpen($rollCall);
            $person = collect($this->lateArrivals($rollCall))->first(fn (array $p): bool => $p['visit_id'] === $visitId && $p['visitor_id'] === $visitorId);

            if ($person === null) {
                return null;
            }

            $entry = $this->addPerson($rollCall, $person, RollCallEntry::SOURCE_LATE);
            $this->audit->record('roll_call.person_added', subject: $rollCall, site: $rollCall->site_id, context: ['entry_id' => $entry->getKey(), 'source' => 'late', 'visitor_id' => $visitorId], actorUserId: $user->getKey());

            return $entry;
        });
    }

    /**
     * Someone found on site who never signed in.
     *
     * @throws RollCallEnded when the roll call ended meanwhile
     */
    public function addManual(RollCall $rollCall, string $name, ?string $note, User $user): RollCallEntry
    {
        return DB::transaction(function () use ($rollCall, $name, $note, $user): RollCallEntry {
            $rollCall = $this->lockOpen($rollCall);
            $name = trim($name);

            $entry = $rollCall->entries()->create([
                'source' => RollCallEntry::SOURCE_MANUAL,
                'first_name' => mb_substr($name, 0, 191),
                'company' => filled($note) ? mb_substr(trim((string) $note), 0, 191) : null,
                'status' => RollCallEntry::ACCOUNTED,
            ]);
            $entry->forceFill(['status_changed_at' => now(), 'status_changed_by_user_id' => $user->getKey()])->save();

            $this->audit->record('roll_call.person_added', subject: $rollCall, site: $rollCall->site_id, context: ['entry_id' => $entry->getKey(), 'source' => 'manual'], actorUserId: $user->getKey());

            return $entry;
        });
    }

    /**
     * @throws RollCallEnded when the roll call ended meanwhile
     */
    public function mark(RollCallEntry $entry, string $status, User $user): void
    {
        if (! in_array($status, RollCallEntry::STATUSES, true)) {
            return;
        }

        DB::transaction(function () use ($entry, $status, $user): void {
            $rollCall = $this->lockOpen($entry->rollCall);
            // The status as it is now, not as the page loaded it.
            $entry = $rollCall->entries()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();

            if ($entry->status === $status) {
                return;
            }

            $from = $entry->status;
            $entry->forceFill(['status' => $status, 'status_changed_at' => now(), 'status_changed_by_user_id' => $user->getKey()])->save();

            $this->audit->record('roll_call.marked', subject: $rollCall, site: $rollCall->site_id, context: [
                'entry_id' => $entry->getKey(),
                'visitor_id' => $entry->visitor_id,
                'person_type' => $entry->person_type,
                'from' => $from,
                'to' => $status,
            ], actorUserId: $user->getKey());
        });
    }

    public function end(RollCall $rollCall, User $user): void
    {
        // Conditional update: when two leads end it at once, only one ends it, audits and sends the
        // report (review 2026-12, L10).
        $endedAt = now();
        $ended = RollCall::query()->whereKey($rollCall->getKey())->whereNull('ended_at')
            ->update(['ended_at' => $endedAt, 'ended_by_user_id' => $user->getKey(), 'updated_at' => $endedAt]);

        if ($ended !== 1) {
            $rollCall->refresh();

            return;
        }

        $rollCall->forceFill(['ended_at' => $endedAt, 'ended_by_user_id' => $user->getKey(), 'updated_at' => $endedAt])->syncOriginal();
        $this->audit->record('roll_call.ended', subject: $rollCall, site: $rollCall->site_id, context: $rollCall->counts(), actorUserId: $user->getKey());

        // The record of the drill or emergency goes to the site's roll-call report recipients.
        SendRollCallReport::dispatch((int) $rollCall->getKey())->afterCommit();
    }

    /**
     * @param  array<string, mixed>  $person
     */
    private function addPerson(RollCall $rollCall, array $person, string $source): RollCallEntry
    {
        return $rollCall->entries()->create([
            'visit_id' => $person['visit_id'],
            'visitor_id' => $person['visitor_id'],
            'source' => $source,
            'first_name' => $person['first_name'],
            'last_name' => $person['last_name'],
            'company' => $person['company'],
            'visitor_type' => $person['visitor_type'],
            'host_name' => $person['host_name'],
            'checked_in_at' => $person['checked_in_at'],
            'safety_notes' => $person['safety'] !== [] ? $person['safety'] : null,
        ]);
    }

    /**
     * Fork: students and staff from the last people sync (nothing while the feature is off).
     * A failure here never stops the roll call: it starts with visitors, the screens say the
     * students and staff are missing, and the error is logged. The savepoint keeps a half
     * inserted list out. Only the error's class and SQLSTATE are logged: a query exception's
     * message carries its bindings, which here are student and staff names.
     *
     * @return array<string, int|bool> counts for the audit context (empty when there are none)
     */
    private function addSchoolPeople(RollCall $rollCall, Site $site): array
    {
        try {
            return DB::transaction(fn (): array => $this->insertSchoolPeople($rollCall, $site));
        } catch (Throwable $e) {
            Log::error('Roll call: students and staff could not be added.', [
                'roll_call_id' => $rollCall->getKey(),
                'exception' => $e::class,
                'sqlstate' => self::sqlState($e),
                'at' => basename($e->getFile()).':'.$e->getLine(),
            ]);
            $rollCall->forceFill(['people_failed' => true])->save();

            return ['people_failed' => true];
        }
    }

    /**
     * The SQLSTATE of a database error (null for other errors), without its message.
     */
    private static function sqlState(Throwable $e): ?string
    {
        for ($source = $e; $source !== null; $source = $source->getPrevious()) {
            if ($source instanceof QueryException || $source instanceof PDOException) {
                return isset($source->errorInfo[0]) ? (string) $source->errorInfo[0] : (string) $source->getCode();
            }
        }

        return null;
    }

    /**
     * Inserted in bulk: a large school adds well over a thousand entries.
     *
     * @return array<string, int>
     */
    private function insertSchoolPeople(RollCall $rollCall, Site $site): array
    {
        $snapshot = $this->people->snapshot($site);

        if ($snapshot['entries'] === []) {
            return [];
        }

        $now = now();
        $rows = array_map(fn (array $entry): array => [
            ...$entry,
            'roll_call_id' => $rollCall->getKey(),
            'source' => RollCallEntry::SOURCE_SNAPSHOT,
            'status' => RollCallEntry::UNACCOUNTED,
            'first_name' => mb_substr((string) $entry['first_name'], 0, 191),
            'last_name' => $entry['last_name'] !== null ? mb_substr((string) $entry['last_name'], 0, 191) : null,
            'group_name' => $entry['group_name'] !== null ? mb_substr((string) $entry['group_name'], 0, 191) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $snapshot['entries']);

        foreach (array_chunk($rows, 500) as $chunk) {
            RollCallEntry::query()->insert($chunk);
        }

        $rollCall->forceFill([
            'students_as_of' => $snapshot['students_as_of'],
            'staff_as_of' => $snapshot['staff_as_of'],
            'attendance_marked' => $snapshot['attendance_marked'],
        ])->save();

        $types = array_count_values(array_column($rows, 'person_type'));

        return ['students' => $types[RollCallEntry::TYPE_STUDENT] ?? 0, 'staff' => $types[RollCallEntry::TYPE_STAFF] ?? 0];
    }

    /**
     * Call inside a transaction. Locks the roll call row and re-reads it, so a change waits for an
     * escalation or end() in progress and is refused once the roll call has ended, instead of
     * landing on a drill whose marks were already copied (issue #15.1). A warden's correction from
     * "accounted" back to "unaccounted" therefore either reaches the emergency or is refused with
     * a message; it is never silently lost.
     */
    private function lockOpen(RollCall $rollCall): RollCall
    {
        $locked = RollCall::query()->whereKey($rollCall->getKey())->lockForUpdate()->firstOrFail();

        if (! $locked->isOpen()) {
            throw new RollCallEnded;
        }

        return $locked;
    }
}
