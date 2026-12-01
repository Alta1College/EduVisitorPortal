<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Tests\Feature\Fork;

use App\Models\Site;
use App\People\Models\PeopleSyncRun;
use App\People\Models\Person;
use App\People\Models\PersonPresence;
use App\People\SiteMapping;
use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * PR 3: staff from the Ready Workforce API (driver ready_workforce). Responses follow the
 * published OpenAPI document (v1.26); made-up people only.
 */
class PeopleReadyWorkforceTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Australia/Sydney';

    private const BASE = 'https://rw.example';

    private const LOC_NORTH = 'a0000000-0000-4000-8000-00000000000a';

    private const LOC_OTHER = 'b0000000-0000-4000-8000-00000000000b';

    private Site $north;

    /** @var array<string, mixed> overrides per path for one test */
    private array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'people.enabled' => true,
            'people.staff_driver' => 'ready_workforce',
            'people.workforce.base_url' => self::BASE,
            'people.workforce.client_id' => 'test-client',
            'people.workforce.client_secret' => 'test-secret',
            'people.workforce.timezone' => self::TZ,
            'people.workforce.page_size' => 2,
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:30', self::TZ));
        $this->north = Site::factory()->create(['timezone' => self::TZ]);
        app(SettingsRepository::class)->saveSite($this->north, [SiteMapping::LOCATION_IDS => self::LOC_NORTH], null);
        Sleep::fake();
    }

    public function test_staff_list_uses_preferred_names_and_keeps_only_the_mobile(): void
    {
        $this->fakeApi();

        $this->artisan('visitorportal:people:sync', ['part' => 'staff'])->assertSuccessful();

        $dee = Person::query()->where('external_id', $this->id(1))->firstOrFail();
        $this->assertSame('Dee', $dee->first_name);
        $this->assertSame('Example', $dee->last_name);
        $this->assertSame('+61412345678', $dee->mobile);
        $this->assertNull(Person::query()->where('external_id', $this->id(2))->firstOrFail()->mobile, 'no personal details (404)');
        $this->assertSame(4, Person::query()->where('type', Person::STAFF)->count(), 'all pages read');

        $run = PeopleSyncRun::query()->sole();
        $this->assertSame('ready_workforce', $run->driver);
        $this->assertSame(1, $run->counts['with_mobile']);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/employees?') && str_contains($request->url(), 'Status=Active'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'payslip') || str_contains($request->url(), 'payroll'));
        $this->assertSame(1, $this->tokenRequests(), 'one token per sync, kept in memory');
    }

    public function test_today_takes_rosters_minus_full_leave_and_relief_clock_ins(): void
    {
        $this->fakeApi();
        $this->artisan('visitorportal:people:sync', ['part' => 'staff']);

        $this->artisan('visitorportal:people:sync', ['part' => 'staff_today'])->assertSuccessful();

        $rows = PersonPresence::query()->with('person')->get()->keyBy(fn (PersonPresence $row): string => $row->person->external_id);
        $this->assertSame([$this->id(1), $this->id(3), $this->id(4)], $rows->keys()->sort()->values()->all());

        $this->assertSame(PersonPresence::ROSTERED, $rows[$this->id(1)]->status, 'pending leave does not remove a shift');
        $this->assertSame(PersonPresence::RELIEF, $rows[$this->id(3)]->status);
        $this->assertNull($rows[$this->id(3)]->ends_at, 'one clocking: still on site');
        $this->assertTrue($rows[$this->id(3)]->starts_at->equalTo(CarbonImmutable::parse('2026-12-02 08:40', self::TZ)));
        $this->assertNotNull($rows[$this->id(4)]->ends_at, 'two clockings: clocked out');
        $this->assertSame($this->north->getKey(), $rows[$this->id(4)]->site_id);

        $counts = PeopleSyncRun::query()->latest('id')->value('counts');
        $this->assertSame(1, $counts['unknown_staff'], 'clocking of someone not in the staff list');
        $this->assertSame(1, $counts['unmapped'], 'shift at a location no site maps');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/time-and-attendance/roster-shifts') && str_contains($request->url(), 'StartDate=2026-12-02'));
    }

    public function test_rate_limits_and_expired_tokens_are_retried(): void
    {
        $calls = 0;
        $this->responses['/employees'] = function () use (&$calls) {
            $calls++;

            return match ($calls) {
                1 => Http::response(['error' => 'slow down'], 429, ['RateLimit-Reset' => '3']),
                2 => Http::response(null, 401),
                default => Http::response([$this->employee(1, 'Dana', 'Example')]),
            };
        };
        $this->fakeApi();
        config(['people.workforce.mobile_numbers' => false]);

        $this->artisan('visitorportal:people:sync', ['part' => 'staff'])->assertSuccessful();

        $this->assertSame(1, Person::query()->count());
        $this->assertSame(2, $this->tokenRequests(), 'new token after the 401');
        Sleep::assertSlept(fn ($duration): bool => (int) $duration->totalSeconds === 3, 1);
    }

    public function test_failures_become_safe_codes_and_change_nothing(): void
    {
        $this->fakeApi();
        $cases = [
            'RW_AUTH_FAILED' => ['/oauth/token' => fn () => Http::response(['error' => 'invalid_client'], 400)],
            'RW_SCOPE' => ['/employees' => fn () => Http::response(null, 403, ['WWW-Authenticate' => 'Bearer error="insufficient_scope"'])],
            'RW_UNAVAILABLE' => ['/employees' => fn () => Http::response(null, 503)],
            'RW_BAD_RESPONSE' => ['/employees' => fn () => Http::response(['not' => 'a list'])],
            'RW_UNREACHABLE' => ['/employees' => fn () => throw new ConnectionException('timeout')],
        ];

        foreach ($cases as $code => $responses) {
            $this->responses = $responses;
            $this->artisan('visitorportal:people:sync', ['part' => 'staff'])->assertFailed();
            $this->assertSame($code, PeopleSyncRun::query()->latest('id')->value('error_code'), $code);
        }

        $this->assertSame(0, Person::query()->count());

        config(['people.workforce.client_secret' => '']);
        $this->artisan('visitorportal:people:sync', ['part' => 'staff'])->assertFailed();
        $this->assertSame('RW_NOT_CONFIGURED', PeopleSyncRun::query()->latest('id')->value('error_code'));
    }

    public function test_locations_are_listed_for_the_site_mapping(): void
    {
        $this->responses['/locations'] = fn (int $page) => Http::response($page === 1 ? [
            ['id' => self::LOC_NORTH, 'code' => 'N', 'name' => 'North Campus'],
        ] : []);
        $this->fakeApi();

        $this->artisan('visitorportal:people:workforce-locations')
            ->expectsTable(['ID', 'Code', 'Name'], [[self::LOC_NORTH, 'N', 'North Campus']])
            ->assertSuccessful();

        $this->responses['/locations'] = fn () => Http::response(null, 403);
        $this->artisan('visitorportal:people:workforce-locations')
            ->expectsOutputToContain('Organisation:Read')
            ->assertFailed();
    }

    private function fakeApi(): void
    {
        $leave = fn (int $n, string $status, string $start, string $end): array => [
            'id' => $this->id(100 + $n), 'employee' => ['id' => $this->id($n), 'name' => 'x'], 'status' => $status,
            'start' => $start, 'end' => $end, 'name' => 'Annual leave',
        ];
        $shift = fn (int $n, string $location, string $start, string $end): array => [
            'id' => $this->id(200 + $n), 'employee' => ['id' => $this->id($n), 'name' => 'x'],
            'location' => ['id' => $location, 'name' => 'Campus'], 'start' => $start, 'end' => $end,
        ];
        $clocking = fn (int $n, string $at, string $location = self::LOC_NORTH): array => [
            'id' => $this->id(300 + $n), 'employee' => ['id' => $this->id($n), 'name' => 'x'], 'clocked' => $at,
            'received' => $at, 'workCode' => 1, 'location' => ['id' => $location, 'name' => 'Campus'],
        ];

        $defaults = [
            '/oauth/token' => fn () => Http::response(['access_token' => 'token-'.bin2hex(random_bytes(4)), 'token_type' => 'Bearer', 'expires_in' => 3600]),
            '/employees' => fn (int $page) => Http::response(match ($page) {
                1 => [$this->employee(1, 'Dana', 'Example'), $this->employee(2, 'Eli', 'Sample')],
                2 => [$this->employee(3, 'Fay', 'Relief'), $this->employee(4, 'Gus', 'Relief')],
                default => [],
            }),
            '/time-and-attendance/leave-applications' => fn (int $page) => Http::response($page === 1 ? [
                $leave(2, 'Approved', '2026-12-02T00:00:00', '2026-12-02T23:59:59'),
                $leave(1, 'Pending', '2026-12-02T00:00:00', '2026-12-02T23:59:59'),
            ] : []),
            '/time-and-attendance/roster-shifts' => fn (int $page) => Http::response($page === 1 ? [
                $shift(1, self::LOC_NORTH, '2026-12-02T08:00:00', '2026-12-02T16:00:00'),
                $shift(2, self::LOC_NORTH, '2026-12-02T08:00:00', '2026-12-02T16:00:00'),
            ] : ($page === 2 ? [$shift(1, self::LOC_OTHER, '2026-12-02T16:30:00', '2026-12-02T18:00:00')] : [])),
            '/time-and-attendance/clockings' => fn (int $page) => Http::response($page === 1 ? [
                $clocking(3, '2026-12-02T08:40:00'),
                $clocking(4, '2026-12-02T07:30:00'),
            ] : ($page === 2 ? [
                $clocking(4, '2026-12-02T09:00:00'),
                $clocking(1, '2026-12-02T07:55:00'),
            ] : ($page === 3 ? [$clocking(9, '2026-12-02T08:00:00')] : []))),
        ];
        Http::fake(function (Request $request) use ($defaults) {
            // Read per request, so a test can change $this->responses after faking once.
            $routes = [...$defaults, ...$this->responses];
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $page = (int) ($query['PageNumber'] ?? 1);

            if (preg_match('#^/employees/([^/]+)/personal-details$#', $path, $match) === 1) {
                return match ($match[1]) {
                    $this->id(1) => Http::response(['preferredName' => 'Dee', 'mobileNumber' => '0412 345 678', 'dateOfBirth' => '1980-01-01T00:00:00', 'homeAddress' => ['line1' => '1 Example St']]),
                    $this->id(2) => Http::response(null, 404),
                    default => Http::response(['preferredName' => null, 'mobileNumber' => '08 9123 4567']),
                };
            }

            return isset($routes[$path]) ? $routes[$path]($page) : Http::response(null, 404);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function employee(int $n, string $given, string $family): array
    {
        return ['id' => $this->id($n), 'givenName' => $given, 'familyName' => $family, 'name' => "{$given} {$family}", 'status' => 'Active'];
    }

    private function id(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    private function tokenRequests(): int
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/oauth/token'))->count();
    }
}
