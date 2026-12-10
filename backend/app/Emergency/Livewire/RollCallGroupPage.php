<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Emergency\Livewire;

use App\Emergency\RollCall;
use App\Emergency\RollCallAccess;
use App\Emergency\RollCallEnded;
use App\Emergency\RollCallEntry;
use App\Emergency\RollCalls;
use App\Models\User;
use App\People\Models\PersonGroup;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Phone-first pages for the people who mark students and staff at the muster point
 * (docs/fork/sis-workforce-roll-call.md): the list of groups (the user's own first), one group,
 * or the staff list for wardens. Refreshes every 5 seconds so two people marking the same group
 * see each other's marks.
 */
class RollCallGroupPage extends Component
{
    public const INDEX = 'index';

    public const GROUP = 'group';

    public const STAFF = 'staff';

    /**
     * Route value for students without a group. Other groups appear hex-encoded (routeKey()), so
     * any code the student system uses works in a URL and none can collide with this one.
     */
    public const NO_GROUP = '_none';

    #[Locked]
    public int $rollCallId;

    #[Locked]
    public string $mode = self::INDEX;

    #[Locked]
    public ?string $group = null;

    public string $search = '';

    /** A mark arrived after the roll call ended. */
    public bool $changeRefused = false;

    public function mount(RollCall $rollCall, string $mode = self::INDEX, ?string $group = null): void
    {
        abort_unless(in_array($mode, [self::INDEX, self::GROUP, self::STAFF], true), 404);
        $this->rollCallId = $rollCall->getKey();
        $this->mode = $mode;
        $this->group = $mode === self::GROUP ? $group : null;
        $this->rollCall();

        if ($mode === self::STAFF) {
            abort_unless($this->access()->canMarkStaff($this->user(), $rollCall), 403);
        }
    }

    /**
     * The URL value for a group code ('' for students without a group).
     */
    public static function routeKey(?string $code): string
    {
        return $code === null || $code === '' ? self::NO_GROUP : bin2hex($code);
    }

    /**
     * The group code from a URL value (null: students without a group). Anything else is a 404.
     */
    public static function codeFromRouteKey(string $key): ?string
    {
        if ($key === self::NO_GROUP) {
            return null;
        }

        abort_unless(preg_match('/^(?:[0-9a-f]{2}){1,64}$/', $key) === 1, 404);

        return (string) hex2bin($key);
    }

    public function mark(int $entryId, string $status): void
    {
        $rollCall = $this->rollCall();
        abort_unless($rollCall->isOpen(), 409);

        $entry = $this->scope($rollCall->entries())->findOrFail($entryId);
        abort_unless($this->access()->canMark($this->user(), $rollCall, $entry), 403);

        try {
            app(RollCalls::class)->mark($entry, $status, $this->user());
        } catch (RollCallEnded) {
            // Ended meanwhile (another warden, or a real emergency replaced the drill).
            $this->changeRefused = true;
        }
    }

    public function render(): View
    {
        $rollCall = $this->rollCall();
        $user = $this->user();
        $timezone = $rollCall->site->timezone ?: (string) config('app.timezone');
        $search = trim($this->search);

        $data = [
            'rollCall' => $rollCall,
            'timezone' => $timezone,
            'statusLabels' => RollCallEntry::statusLabels(),
            'kinds' => RollCall::kinds(),
            'canRun' => $this->access()->canRun($user, $rollCall->site_id),
            'canMarkStaff' => $this->access()->canMarkStaff($user, $rollCall),
            'openNow' => $rollCall->isOpen() ? null : app(RollCalls::class)->openFor($rollCall->site_id),
        ];

        if ($this->mode === self::INDEX) {
            $groups = $rollCall->groupSummaries();
            $mine = PersonGroup::query()->where('site_id', $rollCall->site_id)->where('teacher_user_id', $user->getKey())
                ->pluck('code')->map(fn (string $code): string => mb_strtolower($code))->all();

            return view('emergency.roll-call-groups', [
                ...$data,
                'myGroups' => array_values(array_filter($groups, fn (array $g): bool => in_array(mb_strtolower($g['code']), $mine, true))),
                'groups' => $groups,
                'staff' => $data['canMarkStaff'] ? $rollCall->countsByType()[RollCallEntry::TYPE_STAFF] : null,
                // Searching from the list finds a student in any group.
                'entries' => $search !== '' ? $this->matching($rollCall->entries()->where('person_type', RollCallEntry::TYPE_STUDENT), $search)->get() : null,
            ]);
        }

        $entries = $this->scope($rollCall->entries())
            // Name order only: rows must not move under a thumb after marking.
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id');

        if ($search !== '') {
            $entries = $this->matching($entries, $search);
        }

        $entries = $entries->get();
        $all = $this->scope($rollCall->entries())->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('emergency.roll-call-group', [
            ...$data,
            'entries' => $entries,
            'title' => $this->mode === self::STAFF ? __('Personal') : ($this->scope($rollCall->entries())->value('group_name') ?? __('Ohne Gruppe')),
            'total' => (int) $all->sum(),
            'open' => (int) ($all[RollCallEntry::UNACCOUNTED] ?? 0),
        ]);
    }

    /**
     * Entries this page shows: one group's students, or the staff.
     *
     * @template TQuery of \Illuminate\Database\Eloquent\Relations\HasMany|\Illuminate\Database\Eloquent\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function scope($query)
    {
        return match ($this->mode) {
            self::STAFF => $query->where('person_type', RollCallEntry::TYPE_STAFF),
            self::GROUP => $query->where('person_type', RollCallEntry::TYPE_STUDENT)
                ->when($this->group === null, fn ($q) => $q->whereNull('group_code'), fn ($q) => $q->where('group_code', (string) $this->group)),
            default => $query->where('person_type', RollCallEntry::TYPE_STUDENT),
        };
    }

    /**
     * @template TQuery of \Illuminate\Database\Eloquent\Relations\HasMany|\Illuminate\Database\Eloquent\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function matching($query, string $search)
    {
        $like = '%'.addcslashes(mb_strtolower($search), '\\%_').'%';

        return $query->where(fn ($w) => $w->whereRaw('LOWER(first_name) LIKE ?', [$like])->orWhereRaw('LOWER(last_name) LIKE ?', [$like]))
            ->orderBy('first_name')->limit(50);
    }

    private function rollCall(): RollCall
    {
        $rollCall = RollCall::query()->with('site')->findOrFail($this->rollCallId);
        abort_unless($this->access()->canOpen($this->user(), $rollCall), 403);

        return $rollCall;
    }

    private function access(): RollCallAccess
    {
        return app(RollCallAccess::class);
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
