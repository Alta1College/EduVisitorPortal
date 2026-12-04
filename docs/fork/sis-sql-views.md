<!--
SPDX-FileCopyrightText: 2026 Simon Grant
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Student information system: SQL Server views

Setup guide for the `synergetic_sql` students driver. Part of
[sis-workforce-roll-call.md](sis-workforce-roll-call.md).

The portal reads students, house groups and today's roll marks from **three views** in the
student information system's SQL Server database, through a **login that can only read those
views**. The views were designed for Synergetic, but any SIS on SQL Server works if it can
provide them.

## 1. Create the views (database administrator)

Map the columns from your SIS's own tables. The portal selects exactly these columns and
nothing else, so keep everything else (dates of birth, addresses, medical notes, parents) out
of the views.

Some SIS databases only allow new objects whose names start with a given prefix (Synergetic,
for example, has a trigger that refuses objects not starting with `u`). Name the views with that
prefix (`uvp_students`, `uvp_groups`, `uvp_attendance_today`) and set `SIS_DB_VIEW_PREFIX=u`.
A schema of your own (for example `CREATE SCHEMA vamp AUTHORIZATION dbo`, then
`SIS_DB_SCHEMA=vamp`) keeps the views apart from the SIS's objects; owned by `dbo`, the views
still read the SIS tables without the login needing any rights on them.

### `vp_students`: current, enrolled students

| Column | Type | Required | Notes |
|---|---|---|---|
| `student_id` | text, max 64 | yes | The SIS's stable ID. |
| `first_name` | text, max 191 | yes | Legal first name. |
| `preferred_name` | text, max 191 | no | Shown instead of `first_name` when set. |
| `last_name` | text, max 191 | no | |
| `year_level` | text or number, max 20 | no | |
| `campus_code` | text, max 64 | yes | Matched against each site's **Campus codes** setting, not case-sensitive. |
| `group_code` | text, max 64 | no | House group (class) code. |

### `vp_groups`: house groups

| Column | Type | Required | Notes |
|---|---|---|---|
| `group_code` | text, max 64 | yes | |
| `campus_code` | text, max 64 | yes | |
| `group_name` | text, max 191 | yes | |
| `teacher_email` | text | no | The teacher's sign-in e-mail, used only to match their portal account. |

### `vp_attendance_today`: today's roll marks

| Column | Type | Required | Notes |
|---|---|---|---|
| `student_id` | text, max 64 | yes | |
| `session` | text, max 10 | yes | For example `AM`, `PM`. |
| `status` | text | yes | `present`, `late` or `absent` (any case). Map your SIS's codes in the view. |
| `marked_at` | datetime | yes | When the mark was made. Read in `SIS_DB_TIMEZONE` (default `APP_TIMEZONE`). |

Return today's marks only. Earlier marks are ignored anyway.

Rows with a missing required value or an unknown status are skipped and counted in the sync
run; they never stop the sync.

### Shape of the views

```sql
CREATE VIEW dbo.vp_students AS
  SELECT <id column>          AS student_id,
         <given name column>  AS first_name,
         <preferred name>     AS preferred_name,
         <surname column>     AS last_name,
         <year level column>  AS year_level,
         <campus column>      AS campus_code,
         <house column>       AS group_code
  FROM <students table>
  WHERE <currently enrolled>;
GO
CREATE VIEW dbo.vp_groups AS
  SELECT <code> AS group_code, <campus> AS campus_code, <name> AS group_name, <teacher e-mail> AS teacher_email
  FROM <house groups table>;
GO
CREATE VIEW dbo.vp_attendance_today AS
  SELECT <student id> AS student_id, <session> AS session,
         CASE <attendance code> WHEN <present codes> THEN 'present'
                                WHEN <late codes> THEN 'late'
                                WHEN <absent codes> THEN 'absent'
                                ELSE NULL END AS status, -- never ELSE 'absent'
         <marked time> AS marked_at
  FROM <roll marks table>
  WHERE <marked time> >= CAST(CAST(SYSDATETIME() AS date) AS datetime2);
GO
```

> **Warning: map to `absent` only the codes that mean the student is definitely not on site.**
> The emergency roll call leaves `absent` students off the list. Any other code, such as
> excursion, sick bay, at the office, a part-day code or a code added to the SIS later, must fall
> through to `NULL`. A `NULL` status is skipped and counted in the sync run, and the student stays
> on the roll call as "not marked", which is the safe outcome in an evacuation. Review the code
> list whenever the SIS adds an attendance code.

## 2. Create a read-only login

```sql
CREATE LOGIN visitorportal_ro WITH PASSWORD = '<long random password>', CHECK_POLICY = ON;
GO
USE <sis database>;
CREATE USER visitorportal_ro FOR LOGIN visitorportal_ro;
GRANT SELECT ON dbo.vp_students TO visitorportal_ro;
GRANT SELECT ON dbo.vp_groups TO visitorportal_ro;
GRANT SELECT ON dbo.vp_attendance_today TO visitorportal_ro;
GO
```

Grant nothing else: no roles, no other tables. Because the views and the tables share an owner,
the login can read the views but not the tables behind them.

## 3. Network and encryption

- Allow only the portal server to reach SQL Server (normally TCP 1433).
- The connection is always encrypted (`SIS_DB_ENCRYPT=true`). The server's certificate must be
  trusted by the portal. With a self-signed certificate on a private network, either add it to
  the image's trust store or set `SIS_DB_TRUST_SERVER_CERTIFICATE=true` (still encrypted, but the
  certificate is not verified). A certificate the portal does not trust fails the sync with
  `SIS_TLS_CERTIFICATE`.

## 4. Build the image with the SQL Server driver

The standard image has no SQL Server driver. Build it with Microsoft's ODBC driver 18 and
`pdo_sqlsrv`, which accepts Microsoft's licence (EULA) for the ODBC driver:

```sh
docker build --build-arg WITH_SQLSRV=true -f docker/app/Dockerfile -t eduvp:<tag> .
```

For local development, rebuild the dev image the same way
(`docker compose build --build-arg WITH_SQLSRV=true web queue scheduler`).

## 5. Configure the portal

Server environment (secrets such as the password belong with the other secrets, never in
the repository):

```env
PEOPLE_SOURCES_ENABLED=true
PEOPLE_STUDENTS_DRIVER=synergetic_sql
SIS_DB_HOST=<sql server host>
SIS_DB_PORT=1433
SIS_DB_DATABASE=<sis database>
SIS_DB_USERNAME=visitorportal_ro
SIS_DB_PASSWORD=<password>
SIS_DB_ENCRYPT=true
SIS_DB_TRUST_SERVER_CERTIFICATE=false
SIS_DB_SCHEMA=dbo
SIS_DB_VIEW_PREFIX=         # put before each view name, e.g. u for uvp_students
SIS_DB_TIMEZONE=            # empty: APP_TIMEZONE
```

Then set each pilot site's **Campus codes in the student information system** in Site
settings, and check with:

```sh
php artisan visitorportal:people:sync students
php artisan visitorportal:people:sync attendance
```

The output shows counts only, for example
`students: ok (active 412, deactivated 0, removed 0, groups 18, received 1250, unmapped 838, skipped 0)`.
Students at campuses no site maps are counted as `unmapped` and never stored.

## Error codes

| Code | Meaning |
|---|---|
| `SIS_DRIVER_MISSING` | The image was built without `WITH_SQLSRV=true`. |
| `SIS_NOT_CONFIGURED` | `SIS_DB_HOST` is empty. |
| `SIS_UNREACHABLE` | Network, firewall or server down, or a timeout. |
| `SIS_TLS_CERTIFICATE` | The server's certificate is not trusted (see step 3). |
| `SIS_LOGIN_FAILED` | Wrong user name or password, or the login is disabled. |
| `SIS_VIEW_MISSING` | A view does not exist (or not in `SIS_DB_SCHEMA`, or `SIS_DB_VIEW_PREFIX` does not match). |
| `SIS_COLUMN_MISSING` | A view lacks a column from the tables above. |
| `SIS_PERMISSION` | The login may not read a view. |
| `SIS_QUERY` | Any other database error. |
| `SUSPICIOUS_DROP` | The view returned far fewer students than are active; nothing was changed. |

Codes are all that is stored or logged. Database messages are never kept, because they can
contain data.

## How this was checked

Besides the automated tests (which use an SQLite stand-in), the driver was run against a SQL
Server 2022 container with made-up students:
- reading all three views through a read-only login;
- preferred names and non-English characters;
- today's marks only;
- the login being refused the underlying tables (`SIS_PERMISSION`);
- a wrong password, an unreachable host and an untrusted certificate, each giving its own code.
