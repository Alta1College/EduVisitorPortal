<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People;

use App\Models\Site;
use App\Settings\SettingsRepository;
use Illuminate\Support\Collection;

/**
 * Which site receives which campus (student source) and which workforce locations (staff
 * source), from the site settings. A code listed at two sites goes to the first site by ID.
 */
final class SiteMapping
{
    public const CAMPUS_CODES = 'people.sis_campus_codes';

    public const LOCATION_IDS = 'people.workforce_location_ids';

    public const ATTENDANCE_WINDOWS = 'people.attendance_windows';

    public const SCHOOL_HOURS = 'people.school_hours';

    public const CODE_LIST_PATTERN = '/^\s*[A-Za-z0-9_.\-]{1,64}(\s*,\s*[A-Za-z0-9_.\-]{1,64})*\s*$/';

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * @return Collection<int, Site>
     */
    public function sites(): Collection
    {
        return Site::query()->where('is_active', true)->orderBy('id')->get();
    }

    /**
     * @return array<string, int> lower-case campus code => site id
     */
    public function campusSites(): array
    {
        return $this->codes(self::CAMPUS_CODES);
    }

    /**
     * @return array<string, int> lower-case location id => site id
     */
    public function locationSites(): array
    {
        return $this->codes(self::LOCATION_IDS);
    }

    public function setting(Site $site, string $key): ?string
    {
        $value = $this->settings->forSite($site)->get($key);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * @return list<string>
     */
    public static function split(?string $list): array
    {
        return array_values(array_filter(array_map(fn (string $code): string => strtolower(trim($code)), explode(',', (string) $list)), fn (string $code): bool => $code !== ''));
    }

    /**
     * @return array<string, int>
     */
    private function codes(string $key): array
    {
        $map = [];

        foreach ($this->sites() as $site) {
            foreach (self::split($this->setting($site, $key)) as $code) {
                $map[$code] ??= (int) $site->getKey();
            }
        }

        return $map;
    }
}
