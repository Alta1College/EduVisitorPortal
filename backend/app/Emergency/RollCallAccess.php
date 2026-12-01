<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Emergency;

use App\Models\Site;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Support\ForkPermissions;
use Illuminate\Support\Collection;

/**
 * Who may do what in a roll call (docs/fork/sis-workforce-roll-call.md, "Roll call screens"):
 *
 * - Roll call leads (Run:RollCall at the site): the board, everything.
 * - Markers (Mark:RollCallGroup at the site): the group pages; they mark students.
 * - Wardens (markers listed in the site's "Roll call wardens" setting): the staff page as well.
 *
 * Visitors are marked from the board only.
 */
class RollCallAccess
{
    public const WARDENS = 'people.wardens';

    /** Comma-separated e-mail addresses. */
    public const WARDEN_LIST_PATTERN = '/^\s*[^@\s,;]+@[^@\s,;]+\.[^@\s,;]+(\s*,\s*[^@\s,;]+@[^@\s,;]+\.[^@\s,;]+)*\s*$/';

    public function __construct(
        private readonly OnSiteRegister $register,
        private readonly SettingsRepository $settings,
    ) {}

    public function canRun(User $user, int $siteId): bool
    {
        return $this->register->canAccess($user, $siteId);
    }

    /**
     * Active sites where the user may open running roll calls (as a lead or a marker).
     *
     * @return Collection<int, Site>
     */
    public function sitesFor(User $user): Collection
    {
        $sites = $this->register->sitesFor($user);

        if (! $user->can(ForkPermissions::MARK_ROLL_CALL_GROUP)) {
            return $sites;
        }

        $query = Site::query()->where('is_active', true)->orderBy('name');

        if (! $user->can('ViewAny:Visit')) {
            $query->whereIn('id', $user->assignedSiteIds()->all());
        }

        return $sites->merge($query->get())->unique(fn (Site $site): int => (int) $site->getKey())->sortBy('name')->values();
    }

    public function canOpen(User $user, RollCall $rollCall): bool
    {
        return $this->sitesFor($user)->contains(fn (Site $site): bool => $site->getKey() === $rollCall->site_id);
    }

    public function isWarden(User $user, Site $site): bool
    {
        $emails = array_map('mb_strtolower', array_filter(array_map('trim', explode(',', (string) $this->settings->forSite($site)->get(self::WARDENS)))));

        return $user->email !== null && in_array(mb_strtolower($user->email), $emails, true);
    }

    public function canMarkStaff(User $user, RollCall $rollCall): bool
    {
        return $this->canRun($user, $rollCall->site_id)
            || ($this->canOpen($user, $rollCall) && $this->isWarden($user, $rollCall->site));
    }

    public function canMark(User $user, RollCall $rollCall, RollCallEntry $entry): bool
    {
        if ($this->canRun($user, $rollCall->site_id)) {
            return true;
        }

        return match ($entry->person_type) {
            RollCallEntry::TYPE_STUDENT => $this->canOpen($user, $rollCall),
            RollCallEntry::TYPE_STAFF => $this->canMarkStaff($user, $rollCall),
            default => false,
        };
    }
}
