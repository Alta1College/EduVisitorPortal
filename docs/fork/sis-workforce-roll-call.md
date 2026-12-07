<!--
SPDX-FileCopyrightText: 2026 Simon Grant
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Students and staff in emergency roll calls

Status: **design, for review**. Branch `feature/sis-workforce-roll-call`. Target release v1.1.0.

Today a roll call lists **visitors** who are signed in, plus anyone a warden adds by hand
([phase-9-emergency.md](phase-9-emergency.md)). This design adds the two largest groups on a
school site:

- **Students**, from the school's student information system (SIS). The first connector reads
  **Synergetic**, which receives class rolls from SEQTA.
- **Staff**, from the workforce system. The first connector reads **Ready Workforce**: rosters,
  leave and relief-staff clock-ins.

Everything is **off by default** and generic: a school without these systems uses CSV files or
leaves the feature off. No school-specific values live in code.

## Decisions taken

| Topic | Decision |
|---|---|
| Student data | Read from the Synergetic database through read-only views. Teachers mark rolls in SEQTA, which syncs to Synergetic. |
| Roll times | Students are marked twice a day (morning, afternoon). Attendance syncs every 15 minutes for an hour after each marking window. |
| Late arrivals | Students who arrive late usually appear only in the afternoon roll. Known limitation; wardens can add people by hand. |
| Absent students | Left off the roll call. |
| Medical alerts | Not included. They stay in the SIS. |
| Grouping | Students are grouped by **house group** (the class unit across campuses). |
| Who marks students | The house group's teacher, on a phone at the muster point. If the teacher is away, any staff member signed in with roll call access at that site can mark the group (in practice an education assistant or the chaplain). |
| Staff | Permanent staff: today's roster at the site, minus approved leave. Relief staff: Ready Workforce clock-ins at the site. Relief staff are not in Entra ID. |
| Who marks staff | The site **warden** (usually a teacher). |
| Drills | Students and staff are included in drills too. |
| SMS | Never to students. To staff on site in a **real emergency** only. No parent messages. |
| Sign-off | Risk and Compliance, and IT, before going live. |

## How it fits together

```
 Synergetic (SQL Server)            Ready Workforce (REST API)
   read-only views                     OAuth2 client credentials
        │                                     │
        ▼                                     ▼
  StudentSource driver                 StaffSource driver
  (synergetic_sql | csv | none)        (ready_workforce | csv | none)
        │                                     │
        └──────────────► sync jobs ◄──────────┘
                (nightly lists, attendance and roster windows,
                 one quick refresh when a roll call starts)
                              │
                              ▼
             people tables (current day only, minimal fields)
                              │
                 roll call start: snapshot
                              ▼
        roll call entries: visitors + students + staff
                              │
      board (lead) ─ house group page (teacher) ─ staff page (warden) ─ print
```

The roll call never waits on a source. It always starts from the **last successful sync** and
shows how old that data is. One quick refresh (10 seconds maximum) is tried when the roll call
starts; if it fails, the roll call carries on with what it has.

## Sources

### Students: Synergetic database (driver `synergetic_sql`)

The portal connects to SQL Server with a **read-only login that can only `SELECT` from three
views**. IT creates the views from Synergetic's own tables; the view columns below are the
contract, so a Synergetic upgrade only means updating the views.

| View | Columns | Notes |
|---|---|---|
| `vp_students` | `student_id`, `first_name`, `preferred_name` (nullable), `last_name`, `year_level`, `campus_code`, `group_code` | Current, enrolled students only. |
| `vp_groups` | `group_code`, `campus_code`, `group_name`, `teacher_email` (nullable) | House groups. `teacher_email` matches the teacher's Entra sign-in. |
| `vp_attendance_today` | `student_id`, `session` (`AM`/`PM`), `status` (`present`/`absent`/`late`), `marked_at` | Today's marks only. |

Nothing else is read: no date of birth, address, parents, medical or photo.

Connection:

- PHP needs Microsoft's SQL Server driver (`pdo_sqlsrv` plus the ODBC driver) in the image.
  It is only added when the image is built with `--build-arg WITH_SQLSRV=true`. It does not
  affect MariaDB. Full setup for IT: [sis-sql-views.md](sis-sql-views.md).
- Connection settings come from the environment (`SIS_DB_HOST`, `SIS_DB_PORT`,
  `SIS_DB_DATABASE`, `SIS_DB_USERNAME`, `SIS_DB_PASSWORD`, `SIS_DB_ENCRYPT=true`). Secrets are
  set the same way as other secrets and are never logged.
- The connection is **encrypted** even on a private network. The firewall only allows the
  portal's VM to reach the SQL Server port.
- Queries have a short timeout and run outside any web request.

Talking to the database directly may be outside what the vendor supports. The views keep that
risk small; this needs to be noted in the sign-off.

### Students: CSV (driver `csv`)

The same three tables as CSV files in a folder the portal reads (for example dropped by a
scheduled SIS export). Used by schools with a different SIS, and for tests and demos.

### Staff: Ready Workforce (driver `ready_workforce`)

Ready Workforce has a documented REST API (OpenAPI 3.1, version 1.26 at the time of writing).
Sign-in is OAuth2 client credentials; the portal asks only for **read** scopes.

| Need | Endpoint | Scope |
|---|---|---|
| Sites (setup only, `visitorportal:people:workforce-locations`) | `GET /locations` | `Organisation:Read` (optional) |
| Staff list | `GET /employees` | `Employee:Read` |
| Mobile numbers | `GET /employees/{id}/personal-details` (mobile only is kept) | `Employee:Read` |
| Today's roster | `GET /time-and-attendance/roster-shifts` (filter by location and date) | `Roster:Read` |
| Leave | `GET /time-and-attendance/leave-applications` (today) | `Employee:Read` |
| Relief staff on site | `GET /time-and-attendance/clockings` (filter by location and time) | `Clocking:Read` |

There is a UAT server with test data (`restapi.uat.zambion.com`), which development can use
once ReadyTech issues test credentials.

**Risk:** `Employee:Read` also covers payroll and payslip endpoints. The portal never calls
them, the client secret is stored like other secrets, and responses are reduced to the fields
in this document before anything is saved.

### Staff: CSV (driver `csv`)

For schools without Ready Workforce, and for tests:

| File | Columns |
|---|---|
| `staff.csv` | `staff_id`, `first_name`, `last_name`, `mobile` |
| `staff_today.csv` | `staff_id`, `location_id`, `kind` (`rostered` or `relief`), `starts_at`, `ends_at` (empty for a relief clock-in without clock-out) |

`staff_today.csv` must already leave out anyone on leave.

### CSV rules (both sources)

- UTF-8 (a byte-order mark is fine), comma-separated, one header row. Header names are matched
  without regard to case; extra columns are ignored and never stored.
- Student CSV files use the view columns above: `students.csv`, `groups.csv`,
  `attendance_today.csv`.
- Times are ISO 8601 (`2026-12-02T08:50:00+08:00`); without an offset they are read in
  `APP_TIMEZONE`.
- A file that is missing, larger than `PEOPLE_CSV_MAX_BYTES` or lacks a required column fails
  the run (`CSV_MISSING`, `CSV_TOO_LARGE`, `CSV_HEADER`) and changes nothing. Incomplete or
  invalid rows are skipped and counted.

## Who is on the roll call

When a roll call starts at a site, the snapshot takes:

1. **Visitors:** unchanged (everyone signed in).
2. **Students:** students at that campus who are not marked absent in the **latest session
   marked today**. Before the morning roll has been marked, **every enrolled student** at the
   campus is listed, labelled "Morning roll not marked yet", so nobody is missed.
3. **Staff:** permanent staff with a roster shift at that site that covers now, minus anyone
   on approved leave now (all permanent staff, including office staff, are rostered). Plus
   relief staff whose most recent clock-in today is at that site and who have not clocked out
   (see open question 1).

As now, the snapshot copies what wardens need (name, group, year level), so later syncs or
departures never remove anyone from a running roll call. The roll call shows
"Student attendance as of 09:10" and "Staff roster as of 09:00".

If the snapshot fails (for example the people tables are unavailable), the roll call still
starts with the visitors. The board and group pages say that students and staff could not be
loaded, the error is reported, and the audit entry records `people_failed`.

## Mapping

| Source value | Portal setting | Example |
|---|---|---|
| Synergetic campus code | Site setting **SIS campus code** | `NORTH` |
| Ready Workforce location(s) | Site setting **Workforce location IDs** | `12, 14` |
| House group teacher email | Matched to the portal user with that e-mail (Entra sign-in) | |

A site without these settings gets no students or staff, so the feature can be piloted at one
campus.

## Configuration

Server environment (defaults in `config/people.php`):

| Variable | Default | Meaning |
|---|---|---|
| `PEOPLE_SOURCES_ENABLED` | `false` | Switches the whole feature on. Nothing is synced or scheduled while off. |
| `PEOPLE_STUDENTS_DRIVER` | `none` | `csv` or `synergetic_sql` (SQL Server views; setup in [sis-sql-views.md](sis-sql-views.md), with the `SIS_DB_*` variables). |
| `PEOPLE_STAFF_DRIVER` | `none` | `csv` or `ready_workforce` (setup in [ready-workforce.md](ready-workforce.md), with the `READY_WORKFORCE_*` variables). |
| `PEOPLE_CSV_PATH` | `storage/app/people` | Folder the CSV drivers read. |
| `PEOPLE_CSV_MAX_BYTES` | 10 MB | Largest CSV file accepted. |
| `PEOPLE_NIGHTLY_SYNC_AT` | `02:30` | Nightly list sync (application timezone). |
| `PEOPLE_KEEP_LEFT_DAYS` | `7` | People no longer in the source are removed this many days after they left. |
| `PEOPLE_MAX_DROP_PERCENT` | `50` | A list sync that would deactivate more than this share of 20 or more active people fails with `SUSPICIOUS_DROP` and changes nothing. |
| `PEOPLE_ATTENDANCE_WINDOWS` | `08:30-10:00, 13:00-14:30` | Organisation default for the attendance windows. |
| `PEOPLE_SCHOOL_HOURS` | `07:00-17:00` | Organisation default for school hours. |
| `ROLL_CALL_MARKER_GROUP_IDS` | empty | Entra group object IDs whose members get the `roll_call_marker` role at sign-in (see "Roll call screens"). |

Settings:

- **Organisation settings → Students and staff:** the status of each source and its last
  runs, and the default attendance windows and school hours.
- **Site settings:** attendance windows and school hours for the site, plus settings with no
  organisation default: **Campus codes in the student information system** and **Location IDs
  in the workforce system** (comma-separated), and **Staff wardens** (e-mail addresses).

Command: `php artisan visitorportal:people:sync {part}`, where `part` is `all` (default),
`nightly` (students and staff lists), `windows` (attendance and today's staff when a mapped site
is inside its windows), or one of `students`, `attendance`, `staff`, `staff_today`. The
scheduler runs `nightly` daily and `windows` every 15 minutes. It prints counts or the error
code, never names.

## Sync schedule

All times are in the site's timezone. Every run is recorded (start, end, counts, error code; no
names) and shown in System health on the dashboard.

| What | When (default, all configurable) |
|---|---|
| Students, house groups, staff list, mobile numbers | Nightly, after the backup |
| Student attendance | Every 15 minutes during each **attendance window** (site setting, e.g. `08:45-09:45, 13:15-14:15`) |
| Roster, leave, relief clock-ins | Every 15 minutes during **school hours** (site setting) |
| Everything above | One quick refresh when a roll call starts (10 s maximum). *Not built yet: PR 4 starts from the last successful sync; the refresh is planned with PR 5.* |

Because SEQTA syncs to Synergetic about hourly (to be confirmed with Tes), the attendance
windows should start just after that sync.

## Roll call screens

- **Board (roll call lead):** tabs **Visitors / Students / Staff** (only when the roll call has
  students or staff). The Students tab shows each house group with progress ("18 of 24
  accounted for"), groups with people still open first, and opens the group; searching finds a
  student in any group. The status buttons count the current tab. Late arrivals and people added
  by hand are on the Visitors tab.
- **House group page (teacher):** phone-first. The signed-in teacher sees their own groups first,
  then all groups at the site. Each student has **Here / Left / Not yet**, like visitors. It
  refreshes every 5 seconds, so two people marking the same group see each other's marks.
- **Staff page (warden):** the same layout for staff. Wardens are the site setting **Staff
  wardens** (e-mail addresses of users who also have `Mark:RollCallGroup`). Without a warden the
  lead marks staff.
- **Print:** the lead prints everything: visitors, one page per house group, and a staff page,
  with tick boxes, for power or network failure. A teacher prints their group, a warden the staff.
- **Where markers start:** a **Roll call** link in the menu (`/reception/roll-call`) for users with
  `Mark:RollCallGroup` but not `Run:RollCall`. With one roll call running at their sites it opens
  the group list straight away.

Access:

- New permission **`Mark:RollCallGroup`**: open a running roll call at sites the user can see
  (their assigned sites) and mark students (staff only for wardens). Meant for teaching staff,
  education assistants and the chaplain. Starting and ending roll calls, and marking visitors,
  still need `Run:RollCall`.
- Known design choice: markers can also open **finished** roll calls at their sites (from a link
  or the page they had open), so they can read past student and staff lists there. Marking is
  only possible while the roll call is open. There is no setting to restrict this yet.
- If students and staff cannot be loaded at roll call start, the application log records only
  the error class and SQLSTATE, never the database error message, which would contain names.
- The permission comes with the role **`roll_call_marker`**. It can be given by hand, or at Entra
  sign-in to members of the Entra groups in `ROLL_CALL_MARKER_GROUP_IDS`, through the existing
  OIDC role mapping (`OIDC_SYNC_ROLES=true`, `OIDC_SYNC_ROLES_ON_LOGIN=true`). A group that
  already has a role in that mapping keeps it. The Entra app
  registration must send group IDs in the token (`groups` claim); for users in many groups, limit
  the claim to groups assigned to the application. Removing someone from the group does not take
  the role away unless `OIDC_SYNC_ROLES_REMOVE_UNMAPPED=true`, which only suits deployments where
  every role comes from groups; otherwise an administrator removes it.
- Teachers use the normal Entra sign-in on their phones; with MFA it is quick enough at the
  muster point. Drills are the time to check that every teacher can open their house group page.
  If a sign-in is interrupted (portal session expired), the page returns to the same house group
  after signing in.
- Relief staff cannot sign in (not in Entra) and are never asked to mark anything.

Every mark is audited as now (`roll_call.marked` with entry, from, to, by), so cover arrangements
are visible afterwards.

## Emergency messages

- **Staff (not built yet):** in a real emergency, staff on the snapshot with a mobile number get
  the same emergency SMS as visitors, through MessagePort. Not in drills. Outcomes show on the
  Staff tab. Until this is built, `READY_WORKFORCE_MOBILE_NUMBERS` stays `false` and no staff
  mobiles are read (review 2026-12, M17).
- **Students:** never messaged.
- **Visitors:** unchanged.
- `emergency_notifications` gets a link to the new person rows; masking and retries work as now.

## Data model

Built in PR 1 (`2026_12_01_100000_fork_create_people_tables`):

- `people`: `type` (student or staff), `external_id`, `site_id` (students: their campus's site;
  staff: null, their site comes from today's roster), `first_name` (the preferred name when
  given), `last_name`, `group_code`, `year_level`, `mobile` (encrypted, staff only),
  `is_active`, `left_at`, `synced_at`. Unique on type and external ID. Students at campuses no
  site maps are never stored.
- `people_groups`: `site_id`, `code`, `name`, `teacher_user_id` (matched by e-mail to an active
  portal user; the e-mail itself is not stored).
- `people_presence`: `person_id`, `site_id`, `date` (the site's local date), `status`
  (`present`, `late`, `absent` for students; `rostered`, `relief` for staff), `session`,
  `starts_at`, `ends_at`, `as_of`. Each sync replaces the rows of its type, so only today's
  remain. A student without a row has not been marked yet today.
- `people_sync_runs`: `part`, `driver`, `status`, times, `counts`, `error_code`. Purged after the
  run log retention period by the nightly student sync.

Added in PR 4 (`2026_12_02_100000_fork_add_people_to_roll_calls`):

- `roll_call_entries`: `person_type` (`visitor`, `student`, `staff`; people added by hand are
  visitors), `person_id` (null once the person is purged), `group_code`, `group_name`,
  `year_level`, `presence` (students: `present`, `late` or `unmarked`; staff: `rostered` or
  `relief`). Staff entries keep their shift start or clock-in in `checked_in_at`.
- `roll_calls`: `students_as_of` and `staff_as_of` (the last successful attendance and staff
  syncs when the roll call started) and `attendance_marked` (null without students; false when
  nobody at the site was marked yet today).
- Permission `Mark:RollCallGroup` and role `roll_call_marker`
  (`2026_12_02_100100_fork_create_roll_call_marker_role`). Admins get the permission too.

## Privacy and security

For the Risk and Compliance review:

| Data | Why | Who sees it | Kept |
|---|---|---|---|
| Student name, year level, house group | Account for students in an emergency | Staff with roll call access at that site | While enrolled. Removed by the nightly sync after they leave (7 days). |
| Today's attendance (present or absent) | Leave absent students off | Same | Today only. |
| Staff name, roster today, leave today (yes/no only), relief clock-in | Account for staff | Same | Today only (staff list while employed). |
| Staff mobile (only once staff SMS is built) | Emergency SMS | Never shown; masked on the board | While employed. Encrypted at rest. Not collected by default. |
| Roll call snapshots and marks | Record of the emergency or drill | Same | Visit retention period, as now. |

- No medical, family, address, date of birth or photo data is read.
- Leave type and reason are never stored; only "on leave now".
- Names never appear in logs, sync runs, error messages or emails. The audit log stores entry IDs.
  The roll call report e-mail lists visitors by name as before, but students and staff only as
  counts; their names stay in the portal.
- Connections are encrypted; credentials are secrets; the SQL login can only read the views; the
  Ready Workforce client has read scopes only.
- The whole feature is off until switched on (`PEOPLE_SOURCES_ENABLED=false`), and each site
  only receives people once its mapping is set.
- Development and automated tests use **made-up data only**. Real records are only used in the
  pilot, after sign-off.

## When things fail

| Failure | What happens |
|---|---|
| SIS or Ready Workforce unreachable | Roll call uses the last successful sync and shows a warning with its age. The dashboard flags the failed sync. |
| No attendance marked today yet | Every enrolled student is listed, labelled "Morning roll not marked yet". |
| House group without a matched teacher | The group is still listed; anyone with `Mark:RollCallGroup` can mark it. |
| Network or power down at the muster point | Printed lists (print from the board, or a daily pre-print). |
| Someone missing from all lists | Add by hand, as now. |

## Testing

- Fake drivers and fixtures for every source; all automated tests use made-up people.
- The Synergetic driver is tested against a SQL Server container in local development with the
  three views and fixture rows. CI covers the mapping logic with fakes.
- The Ready Workforce driver is tested against recorded responses based on the OpenAPI examples,
  and once against the UAT server when test credentials exist.
- Load: a roll call with 1,500 students and 200 staff must start in under 2 seconds and the
  board must refresh in under 300 ms.

## Delivery plan

| PR | Content | Target |
|---|---|---|
| 1 | Tables, source interfaces, CSV drivers, site settings, sync runs, feature switch | mid Dec |
| 2 | Synergetic SQL driver, image driver, view contract docs for IT | early Jan |
| 3 | Ready Workforce driver (roster, leave, clock-ins, mobiles) | early Jan |
| 4 | Roll call: snapshot of students and staff, board tabs, house group and staff pages, print | Built (draft PR) |
| 5 | Staff SMS, dashboard sync health, operator docs, privacy summary | late Jan |
| Pilot | One campus, chosen in January, with a live drill in Term 1 | Feb |

## Resolved

- **Before the morning roll is marked:** list every enrolled student, labelled
  "Morning roll not marked yet".
- **Teacher sign-in:** normal Entra sign-in with MFA; no long-lived sessions or QR shortcuts.
- **Permanent staff:** all are rostered in Ready Workforce, including office staff.

## Open questions (waiting on vendors)

1. **Relief staff clock-out:** the driver assumes clockings alternate in and out (odd number:
   still on site). Confirm with one sample from the UAT server, or with ReadyTech, whether a
   work code marks in and out instead.
2. **SEQTA to Synergetic sync:** confirm timing with Tes.
3. **Ready Workforce scopes:** can ReadyTech issue a client with read scopes only, ideally
   without payroll access?
