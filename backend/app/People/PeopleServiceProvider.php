<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People;

use App\People\Console\ListWorkforceLocations;
use App\People\Console\SyncPeople;
use App\People\Sources\Sql\SqlViewStudentSource;
use App\Support\ForkPermissions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Students and staff from the school's systems for emergency roll calls
 * (docs/fork/sis-workforce-roll-call.md). Nothing is scheduled while the feature is off.
 */
class PeopleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The SIS connection lives here rather than in config/database.php (an upstream file).
        $name = 'database.connections.'.SqlViewStudentSource::CONNECTION;

        if (config($name) === null) {
            $sis = (array) config('people.sis');
            config([$name => [
                'driver' => 'sqlsrv',
                'host' => $sis['host'] ?? null,
                'port' => $sis['port'] ?? 1433,
                'database' => $sis['database'] ?? null,
                'username' => $sis['username'] ?? null,
                'password' => $sis['password'] ?? null,
                'charset' => 'utf8',
                'prefix' => '',
                'prefix_indexes' => true,
                'encrypt' => ($sis['encrypt'] ?? true) ? 'yes' : 'no',
                'trust_server_certificate' => ($sis['trust_server_certificate'] ?? false) ? 'true' : 'false',
                'login_timeout' => $sis['login_timeout'] ?? 10,
                'options' => defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')
                    ? [\PDO::SQLSRV_ATTR_QUERY_TIMEOUT => (int) ($sis['query_timeout'] ?? 30)]
                    : [],
            ]]);
        }

        // Members of these Entra groups get the roll call marker role at sign-in, through the
        // OIDC role mapping (config/sso.php is upstream, so the groups are added here).
        $groups = array_filter(array_map('trim', explode(',', (string) config('people.marker_group_ids'))));

        if ($groups !== []) {
            $mapping = (array) config('sso.oidc.role_mapping', []);

            // A group that already has a role keeps it: overwriting it would take that role
            // (e.g. admin) away from its members at their next sign-in.
            foreach ($groups as $group) {
                $mapping[$group] ??= ForkPermissions::ROLL_CALL_MARKER_ROLE;
            }

            config(['sso.oidc.role_mapping' => $mapping]);
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SyncPeople::class, ListWorkforceLocations::class]);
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
