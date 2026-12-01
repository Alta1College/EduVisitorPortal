<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Console;

use App\People\PeopleSources;
use App\People\Sources\ReadyWorkforce\ReadyWorkforceStaffSource;
use App\People\Sources\SourceException;
use Illuminate\Console\Command;

/**
 * Lists Ready Workforce locations (ID, code, name) so administrators can copy the IDs into
 * each site's "Location IDs in the workforce system" setting.
 */
class ListWorkforceLocations extends Command
{
    protected $signature = 'visitorportal:people:workforce-locations';

    protected $description = 'List Ready Workforce location IDs for the site mapping';

    public function handle(PeopleSources $sources): int
    {
        $source = $sources->staff();

        if (! $source instanceof ReadyWorkforceStaffSource) {
            $this->error('The staff driver is not ready_workforce (or people sources are switched off).');

            return self::FAILURE;
        }

        try {
            $locations = $source->locations();
        } catch (SourceException $exception) {
            $this->error('Could not list locations: '.$exception->getMessage().($exception->getMessage() === 'RW_SCOPE' ? ' (needs the Organisation:Read scope)' : ''));

            return self::FAILURE;
        }

        $this->table(['ID', 'Code', 'Name'], array_map(fn (array $location): array => [$location['id'], $location['code'], $location['name']], $locations));

        return self::SUCCESS;
    }
}
