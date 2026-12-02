<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People;

use App\People\Console\SyncPeople;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Students and staff from the school's systems for emergency roll calls
 * (docs/fork/sis-workforce-roll-call.md). Nothing is scheduled while the feature is off.
 */
class PeopleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SyncPeople::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (! config('people.enabled')) {
                return;
            }

            $schedule->command('visitorportal:people:sync nightly')
                ->dailyAt((string) config('people.nightly_at', '02:30'))
                ->withoutOverlapping()
                ->name('visitorportal-people-sync-nightly');

            $schedule->command('visitorportal:people:sync windows')
                ->everyFifteenMinutes()
                ->withoutOverlapping()
                ->name('visitorportal-people-sync-windows');
        });
    }
}
