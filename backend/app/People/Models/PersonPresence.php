<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Today's attendance of a student, or today's roster or relief clock-in of a staff member, at a
 * site. Rows from earlier days are deleted by the next sync.
 *
 * @property int $id
 * @property int $person_id
 * @property int $site_id
 * @property Carbon $date
 * @property string $status
 * @property string|null $session
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property Carbon $as_of
 */
class PersonPresence extends Model
{
    public const PRESENT = 'present';

    public const LATE = 'late';

    public const ABSENT = 'absent';

    public const ROSTERED = 'rostered';

    public const RELIEF = 'relief';

    public $timestamps = false;

    protected $table = 'people_presence';

    protected $fillable = ['person_id', 'site_id', 'date', 'status', 'session', 'starts_at', 'ends_at', 'as_of'];

    protected $casts = [
        'date' => 'date',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'as_of' => 'datetime',
    ];

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
