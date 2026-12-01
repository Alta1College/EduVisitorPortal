<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Emergency\Http;

use App\Emergency\Livewire\RollCallGroupPage;
use App\Emergency\OnSiteRegister;
use App\Emergency\RollCall;
use App\Emergency\RollCallAccess;
use App\Emergency\RollCallEntry;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RollCallController extends Controller
{
    public function onSite(Request $request, OnSiteRegister $register): View
    {
        abort_if($register->sitesFor($this->user($request))->isEmpty(), 403);

        return view('emergency.on-site');
    }

    public function show(Request $request, RollCall $rollCall, OnSiteRegister $register): View
    {
        abort_unless($register->canAccess($this->user($request), $rollCall->site_id), 403);

        return view('emergency.roll-call', ['rollCall' => $rollCall]);
    }

    /**
     * Fork: where teachers and wardens land. One running roll call at their sites opens its group
     * list straight away.
     */
    public function mine(Request $request, RollCallAccess $access): View|RedirectResponse
    {
        $sites = $access->sitesFor($this->user($request));
        abort_if($sites->isEmpty(), 403);

        $rollCalls = RollCall::query()->with('site')
            ->whereIn('site_id', $sites->map(fn (Site $site): int => (int) $site->getKey()))
            ->whereNull('ended_at')->orderByDesc('started_at')->get();

        if ($rollCalls->count() === 1) {
            return redirect()->route('reception.roll-calls.groups', $rollCalls->first());
        }

        return view('emergency.roll-call-mine', ['rollCalls' => $rollCalls, 'kinds' => RollCall::kinds()]);
    }

    public function groups(Request $request, RollCall $rollCall, RollCallAccess $access): View
    {
        return $this->groupPage($request, $rollCall, $access, RollCallGroupPage::INDEX);
    }

    public function group(Request $request, RollCall $rollCall, string $group, RollCallAccess $access): View
    {
        return $this->groupPage($request, $rollCall, $access, RollCallGroupPage::GROUP, $group);
    }

    public function staff(Request $request, RollCall $rollCall, RollCallAccess $access): View
    {
        abort_unless($access->canMarkStaff($this->user($request), $rollCall), 403);

        return $this->groupPage($request, $rollCall, $access, RollCallGroupPage::STAFF);
    }

    /**
     * Paper copy (power or network failure, handing to emergency services). Leads print
     * everything: visitors, one page per group, and the staff. Markers print their group
     * (?group=CODE), wardens the staff (?part=staff).
     */
    public function print(Request $request, RollCall $rollCall, RollCallAccess $access): View
    {
        $user = $this->user($request);
        $group = $request->query('group');
        $staffOnly = $request->query('part') === 'staff';

        if (is_string($group)) {
            abort_unless(preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $group) === 1 && $access->canOpen($user, $rollCall), 403);
        } elseif ($staffOnly) {
            abort_unless($access->canMarkStaff($user, $rollCall), 403);
        } else {
            abort_unless($access->canRun($user, $rollCall->site_id), 403);
        }

        $rollCall->load('site');
        $entries = $rollCall->entries()
            ->when(is_string($group), fn ($q) => $q->where('person_type', RollCallEntry::TYPE_STUDENT)
                ->when($group === RollCallGroupPage::NO_GROUP, fn ($g) => $g->whereNull('group_code'), fn ($g) => $g->where('group_code', $group)))
            ->when($staffOnly, fn ($q) => $q->where('person_type', RollCallEntry::TYPE_STAFF))
            ->orderByRaw("CASE status WHEN 'unaccounted' THEN 0 WHEN 'accounted' THEN 1 ELSE 2 END")
            ->orderBy('first_name')->orderBy('last_name')->get();

        $students = $entries->where('person_type', RollCallEntry::TYPE_STUDENT)
            ->groupBy(fn (RollCallEntry $entry): string => (string) ($entry->group_name ?? $entry->group_code ?? ''))
            ->sortKeysUsing('strnatcasecmp');

        return view('emergency.roll-call-print', [
            'rollCall' => $rollCall,
            'entries' => $entries->where('person_type', RollCallEntry::TYPE_VISITOR),
            'studentGroups' => $students,
            'staff' => $entries->where('person_type', RollCallEntry::TYPE_STAFF),
            'showVisitors' => ! is_string($group) && ! $staffOnly,
            'timezone' => $rollCall->site->timezone ?: (string) config('app.timezone'),
            'statusLabels' => RollCallEntry::statusLabels(),
            'kinds' => RollCall::kinds(),
        ]);
    }

    private function groupPage(Request $request, RollCall $rollCall, RollCallAccess $access, string $mode, ?string $group = null): View
    {
        abort_unless($access->canOpen($this->user($request), $rollCall), 403);

        return view('emergency.roll-call-groups-page', ['rollCall' => $rollCall, 'mode' => $mode, 'group' => $group]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
