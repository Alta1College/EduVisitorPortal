<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Models;

use App\Models\Site;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A student or staff member synced from the school's systems (docs/fork/sis-workforce-roll-call.md).
 *
 * @property int $id
 * @property string $type
 * @property string $external_id
 * @property int|null $site_id
 * @property string $first_name
 * @property string|null $last_name
 * @property string|null $group_code
 * @property string|null $year_level
 * @property string|null $mobile
 * @property bool $is_active
 * @property Carbon|null $left_at
 * @property Carbon|null $synced_at
 */
class Person extends Model
{
    public const STUDENT = 'student';

    public const STAFF = 'staff';

    protected $table = 'people';

    protected $fillable = [
        'type', 'external_id', 'site_id', 'first_name', 'last_name', 'group_code', 'year_level',
        'mobile', 'is_active', 'left_at', 'synced_at',
    ];

    protected $casts = [
        'mobile' => 'encrypted',
        'is_active' => 'boolean',
        'left_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    protected $hidden = ['mobile'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function presence(): HasMany
    {
        return $this->hasMany(PersonPresence::class);
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.($this->last_name ?? ''));
    }
}
