<!--
SPDX-FileCopyrightText: 2026 Simon Grant
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Code review — December 2026

A whole-codebase health review of the fork's own code on `develop` at `3e2bf5e`. It covers the
fork modules in `backend/app/` (Settings, Audit, VisitorWorkflow, VisitLog, Credentials,
PublicVisit, Kiosk, QrCheckIn, HostDirectory, Microsoft, Messaging, Teams, Badges, People,
Emergency, Reports and Dashboard), `routes/public.php`, the 29 `*_fork_*` migrations, the public
views, the fork tests in `backend/tests/Feature/Fork`, and the fork's edits to upstream files
compared with `docs/fork/upstream-patches.md`. Untouched upstream code is out of scope.

No application code was changed in this pass. Each finding gives a fix; which fixes to make is a
separate decision.

## Status

| Finding | Status |
|---|---|
| H1 | Fixed in PR 30. Until verified, a returning visitor cannot save an email address or mobile number to the record or close its open sign-ins. Saved answers (credential numbers and photo included) are still reused but cannot be changed: an accepted risk. |
| H2, H3 | Fixed in PR 30. |
| M6, M7, M11, M17, M20, M21, L2, L3, L6, L10, L24–L27 | Fixed in the quick-wins PR. L6 also fixed Graph paging, which never followed `@odata.nextLink` (only the first 999 members of a group were read). |
| M19 | Open: needs the one-time `-s ours` merge on `develop`. |
| Others | Open. |

## Baseline

| Check | Result |
|---|---|
| `bash .local/test.sh` (full suite, separate test database) | **762 passed**, 5,558 assertions, 0 failed (about 19 min) |
| `./vendor/bin/pint --test` | **Pass** (639 files) |

## Method

Six reviewers worked in parallel, one per area: the public boundary; settings, workflow, audit
and credentials; People and Emergency; integrations and badges; reports, dashboard and
migrations; and cross-cutting rules with docs. Each reviewer read its files in full and confirmed
every finding in the code before reporting it. I then checked every High and Medium finding
against the source myself. I corrected one line reference (`MarkdownText`) and moved a few
severities. Findings marked *likely* depend on runtime behaviour that cannot be proved by reading
the code, such as a proxy's Host handling or what the source system puts in `marked_at`.

Severity scale:

- **High:** can cause harm in production (security, child safety, or wrong data that people act
  on), or quietly defeats a hard rule.
- **Medium:** a real bug or rule gap with limited reach, or a design problem that will cost you on
  the next feature.
- **Low:** robustness, consistency or minimisation issues that are worth fixing when you are in
  the file.
- **Nit:** cosmetic.

---

## Overall verdict

**Fundamentally sound and easy to build on, with three issues to fix before relying on it
further.**

The architecture follows the hard rules where it matters most:

- **Rule 5 holds.** Kiosk and QR are thin subclasses of one `VisitorSignIn` component. Every
  channel ends in a single `RegisterArrival` command, and every departure in a single
  `RecordDeparture` command.
- **Rule 6 holds throughout.** Badges are queued after the arrival transaction. Host notifications
  are `ShouldQueue` and `afterCommit`. A notification failure after check-in is reported, not
  rethrown. The sign-out mail goes out after the response, inside a try/catch.
- **No database IDs reach the browser.** Identity properties are `#[Locked]`, and tokens are
  random, hashed and bound to a site.

Other modules are careful too:

- **Sync jobs:** they read everything before writing, use fixed error codes, and guard against
  sudden drops in the student and staff lists.
- **Audit log:** it is append-only at both model and trigger level, and its logger never throws.
- **Settings:** an allow-list registry with no secrets stored in the database.
- **Workflow engine:** the server is authoritative and discards answers to hidden fields.
- **No organisation-specific code:** no tenant, domain or school name is hard-coded anywhere in
  core.

The test suite is large (762 tests) and uses made-up data throughout.

The problems fall into four groups:

1. **Three High findings.**
   - A returning visitor who has not proved their identity can still write an email address into
     a blank field on someone else's record (H1).
   - Running `config:cache`, which happens on every container start, freezes the database settings
     in as the defaults (H2).
   - The documented SIS attendance view template can drop students from the emergency roll call
     (H3).
2. **Fail-unsafe edges in the roll-call data paths.** The attendance, staff-on-shift and group
   feeds have no drop guard (M3), and the staff shift window has no grace period (M4).
3. **Drift.**
   - `CLAUDE.md`, `upstream-sync.md`, `scheduler.md` and the example env files have fallen behind
     the code.
   - `upstream-patches.md` misses several upstream edits.
   - The upstream baseline merge was never recorded (M19), so the next upstream merge will be
     painful.
4. **Some duplication** between Dashboard and Reports, and between the two Microsoft Graph
   clients, plus wiring spread across providers. None of it is serious, but it makes the next
   module a little harder to add.

**Readiness for a SEQTA attendance driver:** close, with one structural blocker (M18). Attendance
is a method on `StudentSource`, so it is tied to the students driver. Add an `AttendanceSource`
with its own `PEOPLE_ATTENDANCE_DRIVER` setting before writing the driver. Fix H3 and M3 first:
a new attendance feed makes the "absent" mapping and the missing feed guard matter more.

---

## Findings

### High

#### H1. An unverified returning visitor can take over a record through blank fields

**Location:** `backend/app/PublicVisit/ReturningVisitors.php:181`, `backend/app/PublicVisit/Commands/RegisterArrival.php:87,95-97`

**Problem:** `merge()` only keeps the saved value when the saved field is filled:

```php
if (! is_string($value) || trim($value) === '' || (! $verified && filled($visitor->{$field}))) {
```

A blank saved field therefore takes whatever was typed, and `RegisterArrival` saves it onto the
matched record (`$returning->fill(array_filter($details, …))->save()`). This is the takeover
chain on the internet-facing `/visit/{token}` page:

1. Look up a phone-only visitor and choose "That's me".
2. Type your own email address into the blank email field. It is saved onto the victim's record.
3. Next time, choose "Change my details". The one-time code now goes to your address.
4. Enter the code. The victim's details and remembered answers load into the page.

A confirmed but unverified "That's me" has two further effects:

- It closes the victim's open attendance (`closeForgottenAttendances`).
- It reuses their saved credential answers (`mergeAnswers`, where
  `$locked = ! $verified && $response->file_path === null`). A credential check can then pass on
  someone else's WWCC-type number.

**Why it matters:** it discloses visitor PII, hijacks the identity anchor used for verification,
and gets past a child-safety credential check. Phase 11 still lists item A as open.

**Fix:**

- Until the visitor is verified, ignore typed values for saved fields altogether, and never accept
  `email`. Treat differing input as a new visitor.
- Reuse credential and file answers, and close earlier attendances, only when the visitor is
  verified.
- Optionally, turn returning-visitor recognition off on `Channel::Qr`.
- Add tests for each path. `test_without_a_saved_email_details_cannot_be_changed_on_screen` stops
  just short of this one.

#### H2. `config:cache` freezes the stored settings in as the "environment defaults"

**Location:** `backend/app/Settings/SettingsServiceProvider.php:35-37`, `backend/app/Settings/SettingsRepository.php:109-123,289-300`, `docker/app/entrypoint.sh:95`

**Problem:**

- The overlay runs in a `booting` callback. `config:cache` boots the console kernel (and with it
  every provider) before it serialises the config.
- So the cached config already holds the values in `app_settings` at that moment. In production
  the entrypoint runs `config:cache` on every start, after the database is healthy.
- On every later request, `captureDefaults()` reads those values as the env defaults
  (`$this->defaults[$key] = $this->config->get($key);`).

Two reviewers found this independently.

**Why it matters:** clearing a setting falls back to the value stored at the last restart, not the
env default. For example, clearing the weekly or monthly report recipients to stop a report keeps
sending it, including the monthly report, which contains names. The admin hint "Leave empty for
the default: …" shows the stale value. This contradicts phase-2 ("clearing a field reverts to
them").

**Fix:**

- In the booting callback, skip the overlay when
  `$this->app->runningConsoleCommand('config:cache', 'optimize')`. Alternatively, capture defaults
  from a copy of the config taken before any overlay.
- Add a test that runs the fresh-configuration path with a stored row and asserts that the default
  is unchanged.

#### H3. The SIS attendance view template maps every unknown code to "absent"

**Location:** `docs/fork/sis-sql-views.md:86`, consumed by `backend/app/People/RollCallPeople.php:82`

**Problem:** IT staff are told to copy:

```sql
CASE <code> WHEN <present> THEN 'present' WHEN <late> THEN 'late' ELSE 'absent' END
```

The roll call leaves absent students off (`if ($mark === PersonPresence::ABSENT) { continue; }`).
Any code nobody mapped, such as excursion, sick bay, at the office, a part-day code or a new SIS
code, quietly removes that student from the emergency list.

The driver itself fails safe, because `Rows::attendance` skips unknown statuses and the student
stays listed as "not marked". The template removes that protection.

**Why it matters:** a student who is on site can be missing from an evacuation roll call.

**Fix:**

- Change the template to `WHEN <absent codes> THEN 'absent' ELSE NULL`.
- Add a warning that only codes meaning "definitely not on site" may map to `absent`.
- Check the production view.

### Medium

#### M1. A rehired host breaks the Entra sync for good, and the failure is not audited

**Location:** `backend/app/HostDirectory/Entra/EntraHostSync.php:191-200,319-326`, `:91`

**Problem:** take a member with a new Entra object ID but an email that already exists locally,
for example a rehire or a recreated account.

- The sync matches the existing user by email and calls `link()`. That inserts a second
  `directory_accounts` row and violates `unique(['provider','user_id'])`.
- The `QueryException` rolls back the whole run. `run()` only catches `EntraSyncException`, so no
  `host_directory.sync_failed` event is written.
- The same thing happens every hour.

**Why it matters:** one rehire silently freezes host provisioning and deprovisioning for the
whole organisation.

**Fix:**

- When the matched user already has an Entra link whose ID is no longer a member, move that link
  to the new ID (`external_id`). If the old ID is still a member, skip the new one and count it as
  a conflict.
- Catch `Throwable` around `apply()`, audit `sync_failed`, then rethrow.
- Add a test.

#### M2. The Entra sync re-activates hosts an administrator deactivated

**Location:** `backend/app/HostDirectory/Entra/EntraHostSync.php:263-265`

**Problem:** on every run, each sync-created account that is still in a group is set back to
`is_active = true` (`$changes['is_active'] = true`).

**Why it matters:** a manual lock-out in the portal lasts at most an hour, and with
`invited_only` sign-in that person can log in again. Neither the UI nor the docs say so.

**Fix:**

- Reactivate only accounts that the sync itself deactivated. Record that with a new
  `deactivated_by_sync_at` column on `directory_accounts`.
- Document this in phase-10 and add a test.

#### M3. The attendance, staff-on-shift and group feeds have no drop guard

**Location:** `backend/app/People/PeopleSync.php:205` (attendance), `:315` (`staff_today`), `:416` (groups)

**Problem:**

- Only the student and staff *list* syncs have the `SUSPICIOUS_DROP` guard.
- Attendance and `staff_today` clear and rewrite every row.
- The groups sync deletes every group missing from the feed:
  `PersonGroup::query()->whereNotIn('id', $kept)->delete()`.

**Why it matters:** a feed that succeeds but is empty or wrong wipes the data without an error.
For example, Ready Workforce could answer `200 []`, or the attendance view could mark everyone
absent. Then every staff member, or every student, is missing from the next roll call, and
`as_of` still looks fresh.

**Fix:**

- Guard each part. Refuse the update when the row count falls by more than N% from the last
  successful run during school hours, or when more than X% of a site's students are absent.
- Bring groups under the student guard.
- Add tests.

#### M4. Staff appear on the roll call only during the exact shift window

**Location:** `backend/app/People/RollCallPeople.php:110-111`

**Problem:** `starts_at <= now` and `ends_at > now`. A teacher who arrives at 08:15 for an 08:30
shift, or stays 10 minutes after the shift ends, is not listed.

**Why it matters:** this fails unsafe. It matches the design doc, but the doc does not weigh the
risk.

**Fix:**

- Add a configurable grace period, for example 60 minutes either side.
- List people inside the grace period as "outside shift" rather than leaving them out.

#### M5. The one-time code's attempt limit is not atomic

**Location:** `backend/app/PublicVisit/ReturningVisitorCodes.php:102-123`, `backend/app/PublicVisit/Livewire/Concerns/RecognisesReturningVisitors.php:175-206`

**Problem:**

- `verify()` reads `attempts`, increments it and writes it back with `Cache::put` on the database
  cache store.
- There is no `RateLimiter` on verification. Sending has one (line 148), and lookup has one
  (line 95).
- Livewire requests can be replayed in parallel, so concurrent guesses all read the same count.

**Why it matters:** the limit of 5 attempts is what makes a 10⁶ code space safe. It is likely
exploitable, but not exploited here.

**Fix:**

- Keep a separate attempts key updated atomically with `Cache::increment`, or use
  `RateLimiter::hit` keyed by challenge ID. Check it before comparing the code.
- Add `RateLimiter::attempt('public-returning-verify|'.$scope, …)`.

#### M6. Emailed sign-out links can take their host from the request

**Location:** `backend/app/PublicVisit/PublicUrl.php:21`, used at `RegisterArrival.php:217`

**Problem:** when the "Public address" setting is empty, the base URL is `request()->root()`.
That ignores `URL::forceRootUrl` (`AppServiceProvider.php:59`), so Phase 11 fix #12 does not
cover the sign-out mail.

**Why it matters:** suppose the app answers requests with any `Host` header. Then anyone can sign
in with any email address and make the school's mail server send that address a link to their
own domain. Whether this works depends on how the proxy validates Host (*likely*).

**Fix:** fall back to `config('app.url')` or `url('/')`, never `request()->root()`.

#### M7. QR sign-in keeps working at a deactivated site

**Location:** `backend/app/QrCheckIn/SiteQrLinks.php:56`

**Problem:** `find()` checks only `is_enabled`. Kiosks stop at an inactive site, because
`Kiosk::scopeActive` checks `site.is_active`.

**Why it matters:** visitors can sign in at a closed site, and hosts are notified. The two
channels behave differently.

**Fix:** add `->whereHas('site', fn ($q) => $q->where('is_active', true))` to `find()` and
`enabledForSite()`, plus a test.

#### M8. The Credentials page is not scoped by site

**Location:** `backend/app/Credentials/CredentialRegister.php:117-140,154-173`, `backend/app/Credentials/Livewire/CredentialsPage.php:99-111,148`

**Problem:**

- Receptionists get `Check:Credentials`, and upstream scopes receptionists to their sites.
- `search()` and `needingAttention()` query credentials across the whole organisation, and show
  the visitor's name, email and decrypted number.
- `check()` accepts any credential ID.
- Only the site dropdown is scoped.

**Why it matters:** visitor identity and credential numbers are disclosed across sites, and
check status can be changed across sites.

**Fix:**

- Limit search, attention and `check()` to visitors with attendance at `assignedSiteIds()`,
  unless the user has `ViewAny:Visit`.
- If organisation-wide access is intended, document it as a decision instead.

#### M9. "On site now, check needed" misses organisation-wide credential questions

**Location:** `backend/app/Credentials/CredentialRegister.php:186-192`

**Problem:**

- The join is `form_field_assignments.visitor_type_id = visit_visitor.visitor_type_id`, so an
  assignment for all visitor types (`visitor_type_id IS NULL`) never matches.
- `form_field_assignments.site_id` and `form_fields.is_active` are ignored.

**Why it matters:** a credential question asked of everyone never flags anyone. A question
assigned only at site A flags visitors at site B. This diverges from `WorkflowResolver`.

**Fix:**

- Join on `(visitor_type_id IS NULL OR = …)` and `(site_id IS NULL OR = visits.site_id)`, and
  require `is_active`. Better still, derive the list from `WorkflowResolver`.
- Add a test with an organisation-wide assignment.

#### M10. Privilege changes are not audited

**Location:** `backend/app/Audit/AuditServiceProvider.php:41-42`

**Problem:** nothing records user creation, role or permission assignment, Shield role edits,
`is_active` changes, or `CredentialType` changes. Sites, kiosks, visitor types, fields and
policies are audited.

**Why it matters:** privilege escalation is the most security-relevant configuration change.

**Fix:** observe `User` (record the names of changed role-relevant fields), Spatie role and
permission attach/detach, and `CredentialType`, using the same audit pattern.

#### M11. One failed recipient group stops all later scheduled reports

**Location:** `backend/app/Reports/Reports.php:49-65`

**Problem:** `Mail::to($group['emails'])->send($mail)` runs synchronously in the loop with no
try/catch.

**Why it matters:** an SMTP or Graph error for one group means the remaining sites get nothing,
with no retry and no audit.

**Fix:**

- Catch each send separately, then `report()` it and audit `report.failed`.
- Or dispatch one queued job per group with retries, as `SendRollCallReport` already does.
- Add a test.

#### M12. Dashboard credential counts disagree with the credential model

**Location:** `backend/app/Dashboard/DashboardStats.php:164-169` vs `backend/app/Credentials/VisitorCredential.php:90-103`

**Problem:**

- The dashboard rebuilds the states in SQL with a fixed 30-day window.
- The model uses each type's `expiry_warning_days` and `recheck_days`, has a `RECHECK_DUE` state,
  and treats valid-but-never-checked as unchecked.

**Why it matters:** the tiles disagree with the Credentials page and the monthly report, and
re-checks that are due never appear on the dashboard.

**Fix:** compute the states in one place, either a shared query builder that reads the per-type
columns or `CredentialRegister`.

#### M13. The monthly report lists every credential holder who has ever visited

**Location:** `backend/app/Reports/ReportData.php:183-190`

**Problem:** the `whereExists` on `visit_visitor` has no date limit, and expired credentials stay
`EXPIRED` for good.

**Why it matters:** every month the report emails up to 500 names and companies of long-gone
one-off contractors. That works against data minimisation and buries the people who need action.

**Fix:** limit the list to people who signed in within a configurable window (for example 12
months) or who have an upcoming visit.

#### M14. Exceptions that may carry personal data still reach the error log

**Location:**

- `backend/app/PublicVisit/Commands/RegisterArrival.php:168,230,334`
- `backend/app/VisitorWorkflow/WorkflowRecorder.php:133`
- `backend/app/Emergency/Broadcast/EmergencyBroadcast.php:69,276`
- `backend/app/Emergency/Broadcast/SendEmergencyEmail.php:76`
- `backend/bootstrap/app.php:38`

**Problem:** PR #28 made the roll-call path log only the class and SQLSTATE, because a
`QueryException` message includes its bindings. Elsewhere, `report($e)` is still called on
`Throwable`s that can be query exceptions carrying visitor data, or mail transport errors that
repeat the recipient address. `withExceptions` is empty.

**Why it matters:** visitor PII can end up in `laravel.log` and `failed_jobs`. The same applies
to the Teams `ConnectionException` (L1). *Likely*: it depends on which exception occurs.

**Fix:**

- Add one `reportable` in `bootstrap/app.php` that strips bindings from `QueryException`.
- Move `sqlState()` into a shared `App\Support\SafeLog` helper.
- Use the helper wherever user-supplied data can appear.

#### M15. Anonymous endpoints are registered outside `routes/public.php`, and no test guards the boundary

**Location:** `backend/app/Teams/TeamsServiceProvider.php:33-49` (`/teams/tab`, `/teams/bot/messages`, `/teams/visitor-photo`), `backend/app/Emergency/EmergencyServiceProvider.php:57-60` (`/webhooks/messageport`)

**Problem:** each endpoint is individually sound: it is signed or HMAC-checked and throttled. But
the public surface is no longer in one place, as rule 4 and `CLAUDE.md` describe it.

Related point: every public Livewire *action* goes through `/livewire/update` on the `web` group.
The separate middleware stack therefore covers page loads only, and component-level limiters do
the rest (see M5).

**Why it matters:** a new module can add an anonymous route that a boundary review never sees.

**Fix:**

- Move these routes into `routes/public.php`, or into a `routes/webhooks.php` loaded alongside it.
- Add a test that walks `Route::getRoutes()` and fails on any route without `auth` that is not on
  an allowlist.
- Document the Livewire point in phase-4.

#### M16. Australian phone-number rules are hard-coded in core (rule 2)

**Location:** `backend/app/Emergency/Sms/PhoneNumber.php:35-53`

**Problem:** `04…`/`4…` become `+61`, other `61…` numbers must be `614…`, and any other number
without `+` is rejected. The callers include:

- `People/PeopleSync.php:234` (staff mobiles)
- `Emergency/Broadcast/EmergencyBroadcast.php:208,267`
- `VisitLog/VisitorChangeAudit.php:77`

**Why it matters:** outside Australia, local-format mobiles are dropped silently, so those people
get no emergency SMS.

**Fix:** add a default-region setting (for example `PHONE_DEFAULT_REGION`, default `AU`) and make
Australia one case among several, not the only one.

#### M17. Staff mobile numbers are collected but nothing uses them

**Location:** `backend/config/people.php:57`, `backend/app/People/PeopleSync.php:234`

**Problem:**

- `READY_WORKFORCE_MOBILE_NUMBERS` defaults to `true`.
- The nightly sync calls the per-employee personal-details endpoint and stores an encrypted
  `Person.mobile`.
- Nothing reads `Person.mobile`, because staff SMS (PR 5) is not built.

**Why it matters:** personal data is collected with no purpose yet. The privacy table in
`sis-workforce-roll-call.md:273` justifies it with a feature that does not exist.

**Fix:**

- Default the setting to `false`, and skip the CSV mobile column, until staff SMS ships.
- Mark that section of the doc as "not built".

#### M18. Attendance is tied to the students driver, which blocks SEQTA

**Location:** `backend/app/People/Sources/StudentSource.php:39`, `backend/app/People/PeopleSources.php:222`, `backend/app/People/PeopleSync.php:48`

**Problem:**

- `attendance()` is a method on `StudentSource`, and the attendance part takes its driver name
  from the students driver.
- `skipped()` is a stateful side channel that every driver must reset on each read.

**Why it matters:** "students from Synergetic, attendance from SEQTA" cannot be configured
without restructuring.

**Fix:**

- Add an `AttendanceSource` interface and a `PEOPLE_ATTENDANCE_DRIVER` setting that defaults to the
  students driver.
- Have reads return the records plus a skipped count.
- A SEQTA driver must emit the SIS student IDs, because attendance joins on `people.external_id`.
- If SEQTA is a REST API, move the OAuth, paging and `RateLimit-Reset` handling out of
  `ReadyWorkforceStaffSource` into a small shared HTTP helper. Rule 7 allows that once there are
  two users.

#### M19. The upstream baseline merge was never recorded (rule 3)

**Location:** `docs/fork/upstream-sync.md:27-31`

**Problem:** `git merge-base --is-ancestor 21a67d1 HEAD` is false, and the merge base with
upstream is `edabe4f` ("Initial public release"). The documented one-time
`git merge -s ours --allow-unrelated-histories v0.9.1` was not run.

**Why it matters:** the next upstream merge will start from upstream's first commit and conflict
on everything up to v0.9.1.

**Fix:**

- Run the documented `-s ours` merge on `develop`. It changes no files.
- Record it in `upstream-sync.md`.

#### M20. Repository hygiene (rule 9)

**Location:** `backend/storage/framework/dbg.php`, `.gitignore`, `.dockerignore`

**Problem:**

- `dbg.php` is an ad-hoc workflow debug script with no SPDX header, committed in v1.0.0.
  `.dockerignore` does not exclude it, so it ships in the image.
- `.local/` is ignored only by this clone's `.git/info/exclude`, not by the committed
  `.gitignore`. Any other clone would stage it.
- `.dockerignore` excludes only `backend/.env`. `backend/.env.backup` and `.env.production` would
  be copied into the image.

**Fix:**

- `git rm` the debug script.
- Add `.local/` to the root `.gitignore`.
- Replace the `.dockerignore` line with `backend/.env*` and `!backend/.env*.example`, and add
  `backend/storage/framework/*.php`.

#### M21. `upstream-patches.md` misses several upstream edits, and some lack the copyright line (rules 3 and 8)

**Location:** `docs/fork/upstream-patches.md`

**Problem:** these upstream edits are not listed:

- **Behaviour changes:**
  - `backend/app/Console/Commands/PurgeExpiredVisits.php`: uses `notOnLegalHold()` and
    `withoutCredentials()`.
  - `backend/app/Models/Visit.php`: new `onLegalHold` / `notOnLegalHold` scopes. The semantics are
    unchanged; I checked.
  - `backend/app/Livewire/Portal/VisitShowPage.php:143`: `' bis '` → `'–'`.
- **Schema change:** the `visitors.phone_tail` column (`2026_11_24_100000_fork_add_phone_tail_to_visitors.php`).
- **Other changed files:** `AdminAdministerDepartmentTest.php`, `SECURITY.md`, `.gitignore`,
  `backend/.gitignore`, `docs/decisions.md`, `docs/scheduler.md`,
  `.github/ISSUE_TEMPLATE/documentation.yml`, and the deleted `backend/test-results/.last-run.json`.
- **Cosmetic only:** `backend/config/security.php`, where one blank line was removed.

Five edited upstream PHP files lack `SPDX-FileCopyrightText: 2026 Simon Grant`: the three above,
`config/auth.php` and `config/security.php`.

**Fix:**

- Add the rows.
- Revert the blank-line change in `config/security.php` so it is no longer a diff.
- Add the copyright lines.

### Low

**Integrations, badges and Microsoft**

| # | Where | Problem | Fix |
|---|---|---|---|
| L1 | `backend/app/Teams/TeamsActivityChannel.php:69-75` | Unlinked hosts are addressed by email in the Graph URL. A `ConnectionException` (whose message ends with the URL) is not caught, so the email reaches `failed_jobs` and the log (*likely*). | Catch it and throw a `TeamsNotificationException` with no original attached. |
| L2 | `backend/app/Notifications/Host/{GuestCheckedInMailNotification,VisitCreated,VisitReminderDaily}.php` | No `$backoff`. The worker runs `--tries=3`, so Teams retries after a 429 or 5xx happen within seconds. The daily reminder is most at risk. | `public array $backoff = [30, 120];` |
| L3 | `backend/app/Badges/BadgePrinting.php:128-139` | Test print catches only `BadgePrintException`. An unexpected PNG makes `Bitmap` throw `InvalidArgumentException`, so the admin gets a 500 and no `last_error` is recorded. | Wrap the encoding and rethrow as `BadgePrintException`. |
| L4 | `backend/app/Badges/SocketPrinterTransport.php:29-43` | The timeout applies to each write, not the whole job. A stalled printer can outlast the job's 60 s `$timeout`, and the worker is killed (*likely*). | Track a total deadline in the write loop. |
| L5 | `BadgePrinterResource` host field, `backend/app/Badges/BadgePrinterPolicy.php:19-22` | Admins can point a printer at any host or port, and "Test print" reports whether it is reachable, which makes an internal port probe. The policy is not scoped by site. | Optional allowed-networks setting, reject loopback and link-local addresses, scope the policy by site. |
| L6 | `backend/app/HostDirectory/Entra/EntraGraphClient.php:70` | Paging stops silently after 200 pages and returns a partial list, and missing members are then deactivated. | Throw `EntraSyncException` when the cap is reached. |
| L7 | `backend/app/Messaging/MicrosoftGraphTransport.php:84-88,112-145` | A second copy of the token fetch, cache and 401 retry in `App\Microsoft\GraphAppToken`, giving two cached tokens for one app. | Build the transport on `GraphAppToken::send()`. |

**People and emergency**

| # | Where | Problem | Fix |
|---|---|---|---|
| L8 | `backend/app/People/PeopleSync.php:183` | When two marks have the same `marked_at`, whichever row the view returns last wins (the view has no `ORDER BY`). A PM "present" can lose to an AM "absent" (*likely*). | Break ties in favour of a non-absent status, and add a test. |
| L9 | `backend/app/People/PeopleSync.php:288` | Relief staff added to Ready Workforce today count as `unknown_staff` and are left off until the next night. | Fetch the unknown employees on demand, or run the staff part. |
| L10 | `backend/app/Emergency/RollCalls.php:240-248` | `end()` checks and then saves. Two leads ending at once both audit `roll_call.ended`, and the report is sent twice. | Conditional `whereNull('ended_at')->update()`, then act only if one row changed. |
| L11 | `backend/app/Emergency/Broadcast/SendEmergencyEmail.php:76`, `backend/app/Emergency/Sms/MessagePortGateway.php:143` | The whole transport exception is reported, and MessagePort's `error_help` is logged unchanged, so recipient addresses or numbers may appear (*likely*). | Covered by M14. Strip digit runs from `error_help`. |

**Visit log, workflow and credentials**

| # | Where | Problem | Fix |
|---|---|---|---|
| L12 | `backend/app/VisitLog/VisitNotes.php:40-48` | Appending a note does `refresh()`, concatenates and saves, with no lock, so concurrent notes can be lost. The note text is also copied into the audit log, which outlives visit retention. | Lock the visit row in a transaction. Audit the note's length or hash, not its text. |
| L13 | `backend/app/Credentials/Livewire/CredentialsPage.php:99-101` | `credential.searched` is audited on every re-render and every debounced keystroke. | Search in `updatedQuery()` and audit once per query. |
| L14 | `backend/app/VisitorWorkflow/ResponseValidator.php:36` vs `:71-75` | Conditions are evaluated on raw answers, but stored answers are trimmed. `"yes "` can hide a required follow-up question (*likely*). | Normalise answers before `visibleKeys()`. |
| L15 | `backend/app/Credentials/CredentialRegister.php:306-325`, `backend/app/Credentials/CredentialImportFile.php:27-28`, `backend/app/Filament/Resources/CredentialTypes/CredentialTypeResource.php:68` | Import reads dates day-first only. Column aliases are `wwcc…`, and the helper text says "Working with Children Check (WA)" (rule 2). | Make the date order an import option. Use neutral helper text. |
| L16 | `backend/app/Credentials/CredentialRegister.php:47,59` | `number_hash` is an HMAC keyed with `APP_KEY`. After a key rotation, searches miss and every check resets to unchecked. | Use a dedicated hashing key. |

**Public visitor surface**

| # | Where | Problem | Fix |
|---|---|---|---|
| L17 | `backend/app/PublicVisit/PublicVisitServiceProvider.php:114-120` | The `public-host-search` and `public-arrival` limiters are never attached to anything. The departure limiter counts every request, so visitors behind one NAT share it, and its comment says otherwise. | Delete or use them. Count only failures for departures. |
| L18 | `backend/app/PublicVisit/Commands/ArrivalResult.php` | `$replayed` is never read. `visitId` and `visitorId` are read only by tests. `validateDetails` is a one-line pass-through. | Remove them. |

**Reports and dashboard**

| # | Where | Problem | Fix |
|---|---|---|---|
| L19 | `backend/app/Reports/Exports.php:135-137,159-161`, `backend/app/Reports/Csv.php:34-35` | Exports build the whole CSV in memory and base64-encode it in the Livewire response. They also use the app timezone, not the site's. | Stream from a signed, authorised controller route, and use the site's timezone. |
| L20 | `backend/app/Reports/ReportData.php:113-114,402-409`, `backend/app/Dashboard/DashboardTrends.php:168`, `backend/app/Filament/Widgets/DashboardSafetyWidget.php:42` | Report and dashboard disagree on "Top companies" (per attendance vs. distinct visits). Drill-overdue is worked out twice with different rules. `MAX_VISIT_SECONDS` and the attendances query are copied four times. | One small shared `Attendances` / drill-status class. |
| L21 | `backend/app/Dashboard/DashboardTrends.php:185-190` | The returning-visitor figure groups the entire attendance history, twice. | Start from visitors in the period and use `exists` to find an earlier attendance. |

**Wiring, migrations and housekeeping**

| # | Where | Problem | Fix |
|---|---|---|---|
| L22 | `backend/app/PublicVisit/PublicVisitServiceProvider.php:88-101`, `backend/app/Emergency/EmergencyServiceProvider.php:70` | HostDirectory has no provider: its command and schedule live in the PublicVisit provider. Visit auto-sign-out is scheduled from Emergency. The same audit observer is written out three times. | Give each module its own provider, and add one `AuditLogger::observe()` helper. |
| L23 | `backend/database/migrations/2026_11_17_120200_fork_grant_settings_and_audit_permissions.php:30,47` | Iterates `ForkPermissions::ADMIN`, which has grown since. Its `down()` deletes permissions owned by later migrations. Migrations also call app code (`ReturningVisitors::phoneTail`). | Freeze the list to the migration's original three permissions. |
| L24 | `backend/config/services.php:43`, `backend/.env.example:217`, `docker-compose.demo.yml:47` | `GITHUB_REPO_URL` is dead: its only reader, upstream's widget, was removed. | Remove it, and note the removal in upstream-patches. |
| L25 | `backend/lang/*.json:671,863,924,927` | Four fork lang keys are unused. `EnglishTranslationCoverageTest` misses double-quoted `__("…")`, `trans()`, `@lang()` and `config/`. | Remove the keys and widen the test. |
| L26 | `backend/resources/views/{badges/label,credentials/{index,page,row},emergency/{on-site,on-site-page,roll-call,roll-call-page,roll-call-print}}.blade.php` | Fork views without SPDX headers (rule 8). | Add the Blade SPDX comment. |
| L27 | `backend/lang/{en,de,fr,cs}.json:580`, `backend/config/branding.php:37`, `backend/app/Filament/Pages/About.php:38`, `backend/app/Teams/TeamsAppManifest.php:63`, `backend/app/Messaging/Console/SendTestMail.php:38-39` | Product name hard-coded or stale ("Edu Visitor Portal two-factor…", "Welcome to VaMP", `?: 'VaMP'`), or read from `app.name` (rule 10). | Use `:app` placeholders with `config('branding.name')`. |

### Nits

- `backend/app/HostDirectory/HostDirectory.php:15-17`: the interface has one implementation, and
  the docblock ("a Microsoft Entra sync later") no longer describes the design, because Entra
  syncs into local users. Rule 7 allows this boundary; update the comment.
- `backend/app/Support/MarkdownText.php:23`: escaping `<>` before Blade's `{{ }}` shows `&lt;`
  in emails. Remove `<>` from the character class.
- `backend/app/Dashboard/SystemHealth.php:138`: "kiosk not seen" assumes a Saturday–Sunday
  weekend.
- `backend/app/People/PeopleSources.php:113`: an invalid `SIS_DB_VIEW_PREFIX` silently becomes
  `''`, which surfaces as a misleading `SIS_VIEW_MISSING`. Use a distinct error code.
- `SettingsRegistry` and `SettingFields` import People, Emergency, Reports and Teams constants, so
  the settings core depends on feature modules. In the long run, let each module register its own
  settings.
- `VisitorTypeResource.php:97` repeats `SettingsRegistry::COLOR_PATTERN`.
- `WorkflowResolver.php:56` resolves a tie between equally specific assignments by database order.
- The driver name `synergetic_sql` is vendor-specific for what is a generic SQL Server view reader.
  Consider adding an alias such as `sql_views`.

---

## Tests: weak or missing coverage

The suite is large and readable, but these risks have no test:

1. **Returning visitors (H1, M5):**
   - an unverified visitor filling a blank saved field;
   - reusing credential or file answers;
   - closing an attendance on QR;
   - concurrent or repeated code verification.
2. **Settings (H2):**
   - the overlay under `config:cache`;
   - the database-unavailable fallback in `SettingsRepository::remember()`.
3. **Public rate limits:** arrival, host search, returning lookup, code send, sign-out search and
   the `/leave` throttle. Only kiosk enrolment is covered.
4. **Route boundary (M15):** a test that fails on any unauthenticated route not on an allowlist.
5. **QR at an inactive site (M7):** no test. `PublicUrl` under a forged Host header (M6): no test.
6. **Entra:**
   - `@odata.nextLink` paging;
   - a rehire with a new object ID (M1);
   - a manual deactivation that survives a sync (M2);
   - non-Graph failures being audited.
7. **People:**
   - empty attendance, `staff_today` and groups feeds (M3);
   - the staff `SUSPICIOUS_DROP` guard;
   - tied `marked_at` values (L8);
   - `PeopleSync::run` logging no names when an upsert throws;
   - two leads ending a roll call at once (L10);
   - marking on the group page after the roll call has ended.
8. **Credentials:**
   - an organisation-wide assignment (M9);
   - site scoping of the Credentials page (M8);
   - dashboard tiles against `VisitorCredential::state()` with non-default
     `expiry_warning_days` or `recheck_days` (M12).
9. **Reports:**
   - a site timezone different from `APP_TIMEZONE`;
   - a mail failure in one recipient group (M11);
   - the 366-day export cap;
   - the visitors export through the Filament action.
10. **Audit:** role and user changes (M10).
11. **Badges:** the real `SocketPrinterTransport` (only the fake is tested), and a
    non-`BadgePrintException` failure during test print.

---

## Docs that have drifted from the code

| Doc | Drift |
|---|---|
| `CLAUDE.md:90` | "baseline: 413 passing". The suite is now 762. |
| `CLAUDE.md:56-66` | The "Where new code goes" table is missing `Emergency`, `Badges`, `Credentials`, `Teams`, `Reports`, `Dashboard`, `VisitLog`, `QrCheckIn`, `Messaging`, `Microsoft` and the fork Filament code. Line 61's `routes/public.php` claim no longer holds (M15). |
| `docs/fork/upstream-sync.md:48-49` | Gives the migration prefix as `2026_11_*_fork_*` (December migrations exist), and refers to a `CHANGELOG.md` that does not exist (releases are in `docs/releases/`). The baseline merge it describes was never done (M19). |
| `docs/fork/upstream-patches.md` | Missing rows (M21). |
| `docs/scheduler.md` | Lists only `evidence:purge`. Missing: `audit:purge`, `auto-sign-out`, `hosts:sync-entra`, `people:sync`, `public:prune`, `roll-calls:purge`, `reports:send`. |
| `backend/.env.example`, `app.env.example`, `docs/configuration.md` | Missing: `PEOPLE_*`, `SIS_DB_*`, `READY_WORKFORCE_*`, `ROLL_CALL_MARKER_GROUP_IDS`, `AUDIT_RETENTION_DAYS`, `EVIDENCE_RETENTION_DAYS`, `APP_SOURCE_URL`, `VISITOR_PUBLIC_URL`, `RECEPTION_HOST_USER_ID` and the timeout settings. `configuration.md` does not link the fork guides. |
| `docs/fork/phase-0-1-assessment.md:5,19,41` | Says "No application code has been changed", with old test counts, yet `CLAUDE.md` names it as the architecture map. Mark it as a historical snapshot. |
| `docs/fork/phase-2-organisation-configuration.md` | "Audit append-only enforced in the application, not by DB triggers" is wrong now that triggers exist. Lists about 7 site-overridable keys (now about 30). "30 tests" is stale. Its claim that clearing a field reverts to the default is broken by H2. |
| `docs/fork/phase-4-public-boundary.md` | Says the named limiters are "applied by Phase 5 routes" (L17). Item #5, "invalid once signed out by any route", does not hold: a staff check-out never calls `invalidateFor`, and tokens are voided only lazily. Test count is 15 (now 17). |
| `docs/fork/phase-5-kiosk.md` | KioskTest count is 9 (now 13). |
| `docs/fork/phase-7-returning-signout.md` | "Not in this phase: one-time codes by email" contradicts the feature it documents. Test count is 8 (now 11). Says the kiosk lookup loads details and photo, which it no longer does. |
| `docs/fork/phase-10-entra-hosts-and-deployment.md` | "Each run is audited as synced or sync_failed" is untrue for non-Graph failures (M1). The forced reactivation is not mentioned (M2). |
| `docs/fork/phase-11-security-validation.md:46-53` | Items A and B are still open and suggest one-time codes, which now exist. A is only partly closed (H1). "Kiosk shows a returning visitor's details" is stale. The trigger section should say that SQL run as the app account can set `@visitorportal_audit_purge` first, so the triggers stop accidents, not a compromised app. |
| `docs/fork/teams-notifications.md` | Implies that `--tries=3` spaces out retries. It does not (L2). |
| `docs/fork/admin-dashboard.md:106` | "Times use the application timezone": the period and day buckets of reports use the site's timezone. |
| `docs/fork/sis-sql-views.md` | `ELSE 'absent'` (H3). The `GRANT` example ignores the view prefix. |
| `docs/fork/sis-workforce-roll-call.md:8,273` | "Status: design, for review", though PRs #22–#29 are merged. The staff SMS section describes something not built (M17). Says nightly sync times use the site timezone, but `PEOPLE_NIGHTLY_SYNC_AT` uses the app timezone. Says `people_sync_runs` is purged, but only the students part purges it. |
| `README.md:161-173` | The docs table does not link the People guides (`sis-workforce-roll-call.md`, `sis-sql-views.md`, `ready-workforce.md`). |
| Code comments | `People/Sources/StudentSource.php:12` and `StaffSource.php:12` still say "later synergetic_sql" / "later ready_workforce". The `ReturningPhotoController` docblock, the `ReturningVisitors::summary()` docblock and the `$returningSummary` comment describe behaviour that has since changed. |

---

## Quick wins

Each is small and self-contained, with little risk.

1. **H3:** change `ELSE 'absent'` to `ELSE NULL` in `sis-sql-views.md`, add the warning, and check
   the production view.
2. **H2:** skip the overlay during `config:cache` / `optimize` (one condition plus a test).
3. **M6:** `PublicUrl` falls back to `config('app.url')`.
4. **M7:** require an active site for QR links.
5. **M20:** `git rm backend/storage/framework/dbg.php`; add `.local/` to `.gitignore`; widen
   `.dockerignore`.
6. **M17:** default `READY_WORKFORCE_MOBILE_NUMBERS` to `false`.
7. **M11:** catch and audit each report group's send.
8. **L2:** `$backoff` on the three host notifications.
9. **L3, L6, L10:** wrap the bitmap errors; throw at the paging cap; make roll-call `end()`
   conditional.
10. **M21, L26, L27, L24, L25:** patch-list rows, SPDX lines and headers, product-name strings,
    remove `GITHUB_REPO_URL` and the unused lang keys.
11. **Docs:** update `CLAUDE.md` (test baseline, module table), `upstream-sync.md` (prefix,
    changelog), `scheduler.md`, the env examples, and the phase-doc test counts and statuses.
12. **M19:** record the `-s ours` baseline merge (one git command on `develop`, no file changes).

## Larger refactors

Each needs design and tests.

1. **H1 + M5: returning-visitor trust model.**
   - Unverified recognition may only *read* masked data; it never writes, reuses credentials or
     closes attendance.
   - Verification attempts are counted atomically and rate-limited.
   - Add the missing tests.
2. **M3 + M4 + L8 + L9: fail-safe roll-call data.**
   - A drop guard for every feed.
   - A grace period for shifts.
   - Tie-breaking that favours "present".
   - On-demand lookup of relief staff.
3. **M18: attendance as its own source.** An `AttendanceSource` interface with a driver setting
   and a returned skipped count, then the SEQTA driver. Add the shared HTTP helper only once SEQTA
   is the second REST client.
4. **M1 + M2: Entra lifecycle.** Relink on a changed object ID, record sync-made deactivations,
   and audit every failure.
5. **M14: safe exception reporting.** One `reportable` that strips `QueryException` bindings, plus
   a shared helper for the places that report user-supplied data.
6. **M15: one public-route registry.** Move the anonymous routes into the public route files and
   add a route-walking boundary test.
7. **M8 + M9 + M12: credentials consistency.** Site scoping, organisation-wide assignments, and
   one state calculation shared by the page, dashboard and report.
8. **M10: audit privilege changes** (users, roles, permissions, credential types).
9. **M16 + L15: locale out of core.** A default phone region and import date order as settings.
10. **L19–L22 tidy-up.**
    - Shared attendance and drill helpers for Dashboard and Reports.
    - Streamed exports.
    - One provider per module.
    - An `AuditLogger::observe()` helper.
    - Build the mail transport on `GraphAppToken` (L7).
