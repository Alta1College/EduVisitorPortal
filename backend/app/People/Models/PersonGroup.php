<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Models;

use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A house group (class) at a site, with its teacher when their e-mail matches a portal user.
 *
 * @property int $id
 * @property int $site_id
 * @property string $code
 * @property string $name
 * @property int|null $teacher_user_id
 */
class PersonGroup extends Model
{
    protected $table = 'people_groups';

    protected $fillable = ['site_id', 'code', 'name', 'teacher_user_id'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_user_id');
    }
}
