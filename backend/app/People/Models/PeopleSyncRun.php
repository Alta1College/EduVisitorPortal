<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One sync of one part. Holds counts and an error code only, never names or messages.
 *
 * @property int $id
 * @property string $part
 * @property string $driver
 * @property string $status
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property array<string, int>|null $counts
 * @property string|null $error_code
 */
class PeopleSyncRun extends Model
{
    public const STUDENTS = 'students';

    public const ATTENDANCE = 'attendance';

    public const STAFF = 'staff';

    public const STAFF_TODAY = 'staff_today';

    public const PARTS = [self::STUDENTS, self::ATTENDANCE, self::STAFF, self::STAFF_TODAY];

    public const RUNNING = 'running';

    public const OK = 'ok';

    public const FAILED = 'failed';

    public $timestamps = false;

    protected $table = 'people_sync_runs';

    protected $fillable = ['part', 'driver', 'status', 'started_at', 'finished_at', 'counts', 'error_code'];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'counts' => 'array',
    ];
}
