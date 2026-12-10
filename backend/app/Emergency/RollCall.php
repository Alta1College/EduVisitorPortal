<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Emergency;

use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One emergency roll call (or drill) at a site: a snapshot of who was signed in when it started.
 *
 * @property int $site_id
 * @property string $kind
 * @property Carbon|null $broadcast_at
 * @property Carbon|null $broadcast_prepared_at when the message job first ran (fork, issue #15.3)
 * @property Carbon $started_at
 * @property int|null $started_by_user_id
 * @property Carbon|null $ended_at
 * @property Carbon|null $students_as_of
 * @property Carbon|null $staff_as_of
 * @property bool|null $attendance_marked
 * @property bool $people_failed
 * @property int|null $ended_by_user_id
 */
class RollCall extends Model
{
    public const KIND_EMERGENCY = 'emergency';

    public const KIND_DRILL = 'drill';

    /**
     * @var list<string>
     */
    protected $fillable = ['site_id', 'kind', 'started_at', 'started_by_user_id'];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'broadcast_at' => 'datetime',
        'broadcast_prepared_at' => 'datetime',
        'students_as_of' => 'datetime',
        'staff_as_of' => 'datetime',
        'attendance_marked' => 'boolean',
        'people_failed' => 'boolean',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_user_id');
    }

    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by_user_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(RollCallEntry::class);
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }

    /**
     * @return array<string, string>
     */
    public static function kinds(): array
    {
        return [
            self::KIND_EMERGENCY => __('Notfall'),
            self::KIND_DRILL => __('Übung'),
        ];
    }

    /**
     * @return array<string, int> status => count
     */
    public function counts(): array
    {
        $counts = $this->entries()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return array_map(fn (string $status): int => (int) ($counts[$status] ?? 0), array_combine(RollCallEntry::STATUSES, RollCallEntry::STATUSES));
    }

    /**
     * @return array<string, array<string, int>> person type => status => count (every type and status present)
     */
    public function countsByType(): array
    {
        $rows = $this->entries()->toBase()->selectRaw('person_type, status, count(*) as total')->groupBy('person_type', 'status')->get();
        $counts = [];

        foreach (RollCallEntry::TYPES as $type) {
            foreach (RollCallEntry::STATUSES as $status) {
                $counts[$type][$status] = (int) ($rows->first(fn (object $row): bool => $row->person_type === $type && $row->status === $status)?->total ?? 0);
            }
        }

        return $counts;
    }

    /**
     * Students per group, by name: code ('' for students without a group), name and progress.
     *
     * @return list<array{code: string, name: string, total: int, open: int, done: int}>
     */
    public function groupSummaries(): array
    {
        $rows = $this->entries()->toBase()
            ->where('person_type', RollCallEntry::TYPE_STUDENT)
            ->selectRaw('group_code, max(group_name) as group_name, count(*) as total, sum(case when status = ? then 1 else 0 end) as open', [RollCallEntry::UNACCOUNTED])
            ->groupBy('group_code')
            ->get();

        $groups = $rows->map(fn (object $row): array => [
            'code' => (string) ($row->group_code ?? ''),
            'name' => (string) ($row->group_name ?? $row->group_code ?? ''),
            'total' => (int) $row->total,
            'open' => (int) $row->open,
            'done' => (int) $row->total - (int) $row->open,
        ])->all();

        usort($groups, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $groups;
    }

    public function hasPeople(): bool
    {
        return $this->entries()->where('person_type', '!=', RollCallEntry::TYPE_VISITOR)->exists();
    }
}
