<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Students and staff for emergency roll calls (docs/fork/sis-workforce-roll-call.md).
 * Off by default. Students come from the student information system, staff from the
 * workforce system; each has its own driver. Sites receive people only once their mapping
 * (SIS campus codes, workforce location IDs) is set in the site settings.
 */
return [
    'enabled' => (bool) env('PEOPLE_SOURCES_ENABLED', false),

    // none | csv | synergetic_sql
    'students_driver' => env('PEOPLE_STUDENTS_DRIVER', 'none'),

    // synergetic_sql: read-only SQL Server login that can only SELECT from the three views
    // vp_students, vp_groups and vp_attendance_today. Needs the image built with
    // WITH_SQLSRV=true (Microsoft ODBC driver and pdo_sqlsrv).
    'sis' => [
        'host' => env('SIS_DB_HOST'),
        'port' => (int) env('SIS_DB_PORT', 1433),
        'database' => env('SIS_DB_DATABASE'),
        'username' => env('SIS_DB_USERNAME'),
        'password' => env('SIS_DB_PASSWORD'),
        // Encrypt the connection; only trust a self-signed server certificate when told to.
        'encrypt' => (bool) env('SIS_DB_ENCRYPT', true),
        'trust_server_certificate' => (bool) env('SIS_DB_TRUST_SERVER_CERTIFICATE', false),
        // Schema holding the views ('' for none).
        'schema' => env('SIS_DB_SCHEMA', 'dbo'),
        // Put before each view name (vp_students becomes <prefix>vp_students), for databases
        // whose rules only allow new objects with a given prefix. Letters, digits and _ only.
        'view_prefix' => env('SIS_DB_VIEW_PREFIX', ''),
        // Times without an offset in the views are read in this timezone (default APP_TIMEZONE).
        'timezone' => env('SIS_DB_TIMEZONE'),
        'login_timeout' => (int) env('SIS_DB_LOGIN_TIMEOUT', 10),
        'query_timeout' => (int) env('SIS_DB_QUERY_TIMEOUT', 30),
    ],

    // none | csv | ready_workforce
    'staff_driver' => env('PEOPLE_STAFF_DRIVER', 'none'),

    // ready_workforce: OAuth2 client credentials with read scopes only (Employee:Read,
    // Roster:Read, Clocking:Read). Ask ReadyTech for a client without payroll access if possible.
    'workforce' => [
        'base_url' => env('READY_WORKFORCE_URL', 'https://restapi.zambion.com'),
        'client_id' => env('READY_WORKFORCE_CLIENT_ID'),
        'client_secret' => env('READY_WORKFORCE_CLIENT_SECRET'),
        'scopes' => env('READY_WORKFORCE_SCOPES', 'Employee:Read Roster:Read Clocking:Read'),
        // Ready Workforce times carry no offset; they are in the organisation's local time.
        'timezone' => env('READY_WORKFORCE_TIMEZONE'),
        // Read each employee's mobile number (one request per employee, nightly). Off by default:
        // nothing uses staff mobiles until staff emergency SMS is built (review 2026-12, M17).
        'mobile_numbers' => (bool) env('READY_WORKFORCE_MOBILE_NUMBERS', false),
        'page_size' => (int) env('READY_WORKFORCE_PAGE_SIZE', 200),
        'timeout' => (int) env('READY_WORKFORCE_TIMEOUT', 20),
    ],

    'csv' => [
        // Folder with students.csv, groups.csv, attendance_today.csv, staff.csv, staff_today.csv.
        'path' => env('PEOPLE_CSV_PATH', storage_path('app/people')),
        'max_bytes' => (int) env('PEOPLE_CSV_MAX_BYTES', 10 * 1024 * 1024),
    ],

    // Nightly sync of the student, house group and staff lists (app timezone, HH:MM).
    'nightly_at' => env('PEOPLE_NIGHTLY_SYNC_AT', '02:30'),

    // People no longer in the source are removed this many days after they left.
    'keep_left_days' => (int) env('PEOPLE_KEEP_LEFT_DAYS', 7),

    // A list sync that would deactivate more than this share of active people is rejected
    // (an empty or broken export must not wipe the roll call).
    'max_drop_percent' => (int) env('PEOPLE_MAX_DROP_PERCENT', 50),

    // Organisation defaults, editable in Organisation settings and per site.
    // Comma-separated HH:MM-HH:MM windows in the site's timezone, or "off".
    'attendance_windows' => env('PEOPLE_ATTENDANCE_WINDOWS', '08:30-10:00, 13:00-14:30'),
    'school_hours' => env('PEOPLE_SCHOOL_HOURS', '07:00-17:00'),

    // Site-only mapping (no organisation default): comma-separated codes.
    'sis_campus_codes' => null,
    'workforce_location_ids' => null,

    // Site setting only: users (e-mail addresses) who mark the staff in roll calls.
    'wardens' => null,

    /*
    | Entra group object IDs (comma-separated) whose members get the roll_call_marker role at
    | sign-in, through the existing OIDC role mapping (needs OIDC_SYNC_ROLES=true and
    | OIDC_SYNC_ROLES_ON_LOGIN=true). See docs/fork/sis-workforce-roll-call.md.
    */
    'marker_group_ids' => env('ROLL_CALL_MARKER_GROUP_IDS'),
];
