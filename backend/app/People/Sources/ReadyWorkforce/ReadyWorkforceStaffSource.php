<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\People\Sources\ReadyWorkforce;

use App\People\Sources\Rows;
use App\People\Sources\SourceException;
use App\People\Sources\StaffRecord;
use App\People\Sources\StaffShiftRecord;
use App\People\Sources\StaffSource;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Staff from the Ready Workforce REST API (driver ready_workforce;
 * docs/fork/sis-workforce-roll-call.md). Read-only: it calls the employee list, each employee's
 * personal details (mobile number only), roster shifts, leave applications and clockings, and
 * never payroll or payslip endpoints. The access token is kept in memory for one sync only.
 */
final class ReadyWorkforceStaffSource implements StaffSource
{
    /** Leave that keeps a rostered person off site. Pending or cancelling leave does not. */
    private const LEAVE_STATUSES = ['Approved', 'CancellationDeclined'];

    private const MAX_PAGES = 200;

    private int $skipped = 0;

    private ?string $token = null;

    /**
     * @param  array{base_url: string, client_id: ?string, client_secret: ?string, scopes: string, timezone: string, mobile_numbers: bool, page_size: int, timeout: int}  $config
     */
    public function __construct(private readonly array $config) {}

    public function driver(): string
    {
        return 'ready_workforce';
    }

    public function skipped(): int
    {
        return $this->skipped;
    }

    /**
     * @return list<StaffRecord>
     */
    public function staff(): array
    {
        $this->skipped = 0;
        $records = [];

        foreach ($this->paged('/employees', ['Status' => 'Active']) as $employee) {
            $id = (string) ($employee['id'] ?? '');
            $details = $id !== '' && $this->config['mobile_numbers'] ? $this->personalDetails($id) : [];
            $preferred = trim((string) ($details['preferredName'] ?? ''));

            $record = Rows::staff([
                'staff_id' => $id,
                'first_name' => $preferred !== '' ? $preferred : trim((string) ($employee['givenName'] ?? '')),
                'last_name' => trim((string) ($employee['familyName'] ?? '')),
                'mobile' => trim((string) ($details['mobileNumber'] ?? '')),
            ]);

            if ($record === null) {
                $this->skipped++;

                continue;
            }

            $records[] = $record;
        }

        return $records;
    }

    /**
     * Today's roster shifts minus approved leave that covers the whole shift, plus relief staff
     * (people with clockings today and no roster shift). Clockings alternate in and out, so an
     * odd number means the person is still on site.
     *
     * @return list<StaffShiftRecord>
     */
    public function today(): array
    {
        $this->skipped = 0;
        $timezone = $this->config['timezone'];
        $now = CarbonImmutable::now($timezone);
        $date = $now->toDateString();

        $leave = [];

        foreach ($this->paged('/time-and-attendance/leave-applications', ['StartDate' => $date, 'EndDate' => $date]) as $application) {
            $employeeId = (string) ($application['employee']['id'] ?? '');
            $start = Rows::time((string) ($application['start'] ?? ''), $timezone);
            $end = Rows::time((string) ($application['end'] ?? ''), $timezone);

            if ($employeeId !== '' && $start !== null && $end !== null && in_array($application['status'] ?? null, self::LEAVE_STATUSES, true)) {
                $leave[$employeeId][] = [$start, $end];
            }
        }

        $records = [];
        $rostered = [];

        foreach ($this->paged('/time-and-attendance/roster-shifts', ['StartDate' => $date]) as $shift) {
            $record = Rows::shift([
                'staff_id' => (string) ($shift['employee']['id'] ?? ''),
                'location_id' => (string) ($shift['location']['id'] ?? ''),
                'kind' => StaffShiftRecord::ROSTERED,
                'starts_at' => (string) ($shift['start'] ?? ''),
                'ends_at' => (string) ($shift['end'] ?? ''),
            ], $timezone);

            if ($record === null) {
                $this->skipped++;

                continue;
            }

            $rostered[$record->staffId] = true;

            if (! $this->onLeave($leave[$record->staffId] ?? [], $record)) {
                $records[] = $record;
            }
        }

        $clockings = [];

        foreach ($this->paged('/time-and-attendance/clockings', ['From' => $now->startOfDay()->format('Y-m-d\TH:i:s'), 'To' => $now->format('Y-m-d\TH:i:s')]) as $clocking) {
            $employeeId = (string) ($clocking['employee']['id'] ?? '');
            $at = $this->clockedAt($clocking['clocked'] ?? null, $timezone);

            if ($employeeId === '' || $at === null) {
                $this->skipped++;

                continue;
            }

            $clockings[$employeeId][] = ['at' => $at, 'location' => (string) ($clocking['location']['id'] ?? '')];
        }

        foreach ($clockings as $employeeId => $list) {
            if (isset($rostered[$employeeId])) {
                continue; // permanent staff: the roster decides
            }

            usort($list, fn (array $a, array $b): int => $a['at'] <=> $b['at']);
            $last = $list[array_key_last($list)];
            $record = Rows::shift([
                'staff_id' => $employeeId,
                'location_id' => $last['location'] !== '' ? $last['location'] : $list[0]['location'],
                'kind' => StaffShiftRecord::RELIEF,
                'starts_at' => $list[0]['at']->toIso8601String(),
                'ends_at' => count($list) % 2 === 0 ? $last['at']->toIso8601String() : '',
            ], $timezone);

            if ($record === null) {
                $this->skipped++;

                continue;
            }

            $records[] = $record;
        }

        return $records;
    }

    /**
     * Workforce locations, to fill in the sites' "Location IDs" setting. Needs the
     * Organisation:Read scope, which the sync itself does not use.
     *
     * @return list<array{id: string, code: string, name: string}>
     */
    public function locations(): array
    {
        $locations = [];

        foreach ($this->paged('/locations', []) as $location) {
            $locations[] = [
                'id' => (string) ($location['id'] ?? ''),
                'code' => (string) ($location['code'] ?? ''),
                'name' => (string) ($location['name'] ?? ''),
            ];
        }

        return $locations;
    }

    /**
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $periods
     */
    private function onLeave(array $periods, StaffShiftRecord $shift): bool
    {
        $end = $shift->endsAt ?? $shift->startsAt;

        foreach ($periods as [$from, $until]) {
            // Only leave covering the whole shift removes it; partial leave keeps the person on
            // the list (better listed and found than missed).
            if ($from->lessThanOrEqualTo($shift->startsAt) && $until->greaterThanOrEqualTo($end)) {
                return true;
            }
        }

        return false;
    }

    private function clockedAt(mixed $value, string $timezone): ?CarbonImmutable
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return CarbonImmutable::createFromTimestampUTC((int) $value)->setTimezone($timezone);
        }

        return is_string($value) ? Rows::time($value, $timezone) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function personalDetails(string $employeeId): array
    {
        try {
            $details = $this->get('/employees/'.rawurlencode($employeeId).'/personal-details', []);
        } catch (SourceException $exception) {
            if ($exception->getMessage() === 'RW_NOT_FOUND') {
                return [];
            }

            throw $exception;
        }

        // Keep only what the portal uses; date of birth, addresses and next of kin are dropped here.
        return array_intersect_key(is_array($details) ? $details : [], array_flip(['preferredName', 'mobileNumber']));
    }

    /**
     * @param  array<string, scalar>  $query
     * @return \Generator<int, array<string, mixed>>
     */
    private function paged(string $path, array $query): \Generator
    {
        $size = max(1, min(1000, $this->config['page_size']));

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $items = $this->get($path, [...$query, 'PageSize' => $size, 'PageNumber' => $page]);

            if (! is_array($items) || ! array_is_list($items)) {
                throw SourceException::code('RW_BAD_RESPONSE');
            }

            foreach ($items as $item) {
                if (is_array($item)) {
                    yield $item;
                }
            }

            if (count($items) < $size) {
                return;
            }
        }

        throw SourceException::code('RW_TOO_MANY_PAGES');
    }

    /**
     * @param  array<string, scalar>  $query
     */
    private function get(string $path, array $query): mixed
    {
        $retriedAuth = false;

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $response = $this->send(fn () => Http::withToken($this->token())
                ->acceptJson()
                ->timeout($this->config['timeout'])
                ->get($this->url($path), $query));

            if ($response->status() === 401 && ! $retriedAuth) {
                $this->token = null; // expired: fetch a new one once
                $retriedAuth = true;

                continue;
            }

            if (($response->status() === 429 || $response->serverError()) && $attempt < 4) {
                $reset = (int) ($response->header('RateLimit-Reset') ?: 0);
                Sleep::for(max(1, min(30, $reset > 0 ? $reset : 2 ** $attempt)))->seconds();

                continue;
            }

            if (! $response->successful()) {
                throw SourceException::code(self::errorCode($response->status()));
            }

            $json = $response->json();

            if ($json === null && trim($response->body()) !== 'null') {
                throw SourceException::code('RW_BAD_RESPONSE');
            }

            return $json;
        }

        throw SourceException::code('RW_UNAVAILABLE');
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        if (trim((string) $this->config['client_id']) === '' || trim((string) $this->config['client_secret']) === ''
            || ! str_starts_with(strtolower($this->config['base_url']), 'https://')) {
            throw SourceException::code('RW_NOT_CONFIGURED');
        }

        $response = $this->send(fn () => Http::asForm()
            ->acceptJson()
            ->timeout($this->config['timeout'])
            ->post($this->url('/oauth/token'), [
                'grant_type' => 'client_credentials',
                'client_id' => $this->config['client_id'],
                'client_secret' => $this->config['client_secret'],
                'scope' => $this->config['scopes'],
            ]));

        $token = $response->successful() ? $response->json('access_token') : null;

        if (! is_string($token) || $token === '') {
            throw SourceException::code($response->status() >= 500 ? 'RW_UNAVAILABLE' : 'RW_AUTH_FAILED');
        }

        return $this->token = $token;
    }

    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw SourceException::code('RW_UNREACHABLE');
        }
    }

    private function url(string $path): string
    {
        return rtrim($this->config['base_url'], '/').$path;
    }

    public static function errorCode(int $status): string
    {
        return match (true) {
            $status === 401 => 'RW_AUTH_FAILED',
            $status === 403 => 'RW_SCOPE',
            $status === 404 => 'RW_NOT_FOUND',
            $status === 429 => 'RW_RATE_LIMITED',
            $status >= 500 => 'RW_UNAVAILABLE',
            default => 'RW_REQUEST_'.$status,
        };
    }
}
