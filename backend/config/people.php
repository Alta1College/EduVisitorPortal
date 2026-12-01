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

    // none | csv
    'students_driver' => env('PEOPLE_STUDENTS_DRIVER', 'none'),

    // none | csv
    'staff_driver' => env('PEOPLE_STAFF_DRIVER', 'none'),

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
];
