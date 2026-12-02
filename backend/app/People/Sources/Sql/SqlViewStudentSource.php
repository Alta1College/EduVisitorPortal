<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources\Sql;

use App\People\Sources\AttendanceRecord;
use App\People\Sources\GroupRecord;
use App\People\Sources\Rows;
use App\People\Sources\SourceException;
use App\People\Sources\StudentRecord;
use App\People\Sources\StudentSource;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Students from three read-only views in the student information system's SQL Server database
 * (driver synergetic_sql; docs/fork/sis-workforce-roll-call.md). Only the documented columns
 * are selected, so the views may hold nothing else the portal could read by mistake. An optional
 * prefix is put before each view name, for databases that only allow names starting with it.
 */
final class SqlViewStudentSource implements StudentSource
{
    public const CONNECTION = 'people_sis';

    private int $skipped = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $schema,
        private readonly string $timezone,
        private readonly string $viewPrefix = '',
    ) {}

    public function driver(): string
    {
        return 'synergetic_sql';
    }

    public function skipped(): int
    {
        return $this->skipped;
    }

    /**
     * @return list<StudentRecord>
     */
    public function students(): array
    {
        return $this->read('vp_students', ['student_id', 'first_name', 'preferred_name', 'last_name', 'year_level', 'campus_code', 'group_code'], Rows::student(...));
    }

    /**
     * @return list<GroupRecord>
     */
    public function groups(): array
    {
        return $this->read('vp_groups', ['group_code', 'campus_code', 'group_name', 'teacher_email'], Rows::group(...));
    }

    /**
     * @return list<AttendanceRecord>
     */
    public function attendance(): array
    {
        return $this->read('vp_attendance_today', ['student_id', 'session', 'status', 'marked_at'], fn (array $row) => Rows::attendance($row, $this->timezone));
    }

    /**
     * @template T
     *
     * @param  list<string>  $columns
     * @param  callable(array<string, string>): (T|null)  $make
     * @return list<T>
     */
    private function read(string $view, array $columns, callable $make): array
    {
        $this->skipped = 0;
        $records = [];
        $view = $this->viewPrefix.$view;
        $table = $this->schema !== '' ? $this->schema.'.'.$view : $view;

        if ($this->connection->getDriverName() === 'sqlsrv') {
            if (! extension_loaded('pdo_sqlsrv')) {
                throw SourceException::code('SIS_DRIVER_MISSING');
            }

            if (trim((string) $this->connection->getConfig('host')) === '') {
                throw SourceException::code('SIS_NOT_CONFIGURED');
            }
        }

        try {
            foreach ($this->connection->table($table)->select($columns)->cursor() as $row) {
                $values = [];

                foreach ($columns as $column) {
                    $values[$column] = $this->text(((array) $row)[$column] ?? null);
                }

                $record = $make($values);

                if ($record === null) {
                    $this->skipped++;

                    continue;
                }

                $records[] = $record;
            }
        } catch (Throwable $exception) {
            throw SourceException::code(self::errorCode($exception));
        }

        return $records;
    }

    private function text(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_scalar($value) => trim((string) $value),
            default => '',
        };
    }

    /**
     * A short, safe code from the SQLSTATE. Messages are never stored or logged (they can echo
     * data); the message is only looked at to tell a certificate failure from an unreachable host.
     */
    public static function errorCode(Throwable $exception): string
    {
        if ($exception instanceof LostConnectionException) {
            return 'SIS_UNREACHABLE';
        }

        // Laravel may wrap the driver's exception; use the innermost one that carries a SQLSTATE.
        $source = $exception;

        while (! ($source instanceof PDOException || $source instanceof QueryException) && $source->getPrevious() !== null) {
            $source = $source->getPrevious();
        }

        $info = $source instanceof QueryException || $source instanceof PDOException ? ($source->errorInfo ?? []) : [];
        $state = strtoupper((string) ($info[0] ?? $source->getCode()));
        $native = (int) ($info[1] ?? 0);
        $certificate = str_contains(strtolower($source->getMessage()), 'certificate');

        return match (true) {
            str_starts_with($state, '08') && $certificate => 'SIS_TLS_CERTIFICATE',
            str_starts_with($state, '08'), $state === 'HYT00', $state === 'HYT01' => 'SIS_UNREACHABLE',
            $state === '28000' || $native === 18456 => 'SIS_LOGIN_FAILED',
            $state === '42S02' || $native === 208 => 'SIS_VIEW_MISSING',
            $state === '42S22' || $native === 207 => 'SIS_COLUMN_MISSING',
            in_array($native, [229, 230], true) => 'SIS_PERMISSION',
            default => 'SIS_QUERY',
        };
    }
}
