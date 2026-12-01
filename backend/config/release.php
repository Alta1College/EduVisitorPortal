<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
|--------------------------------------------------------------------------
| Release
|--------------------------------------------------------------------------
|
| The one place the running version is recorded (shown on the About page). Bump it with each
| release, together with the release notes in docs/releases/. Releases have working titles
| after Western Australian plants: trees for each major series, wildflowers for minor
| releases (docs/releases/README.md).
|
*/

return [

    'version' => '1.0.1',

    // Major series and minor-release working titles.
    'series' => 'Jarrah',

    'title' => 'Nuytsia',

    // Where the source code of this version is published (GPL-3.0-or-later).
    'source_url' => env('APP_SOURCE_URL', 'https://github.com/Alta1College/EduVisitorPortal'),

    'upstream_url' => 'https://github.com/P0etInc0de/VisitorPortal',

];
