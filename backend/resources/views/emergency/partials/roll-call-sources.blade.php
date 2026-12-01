{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
{{-- How current the student and staff lists are (fork: people sources). Needs $rollCall, $timezone. --}}
@php($asOf = fn ($time) => $time === null ? '—' : $time->copy()->timezone($timezone)->format($time->copy()->timezone($timezone)->isSameDay($rollCall->started_at->copy()->timezone($timezone)) ? 'H:i' : 'd.m. H:i'))
@if ($rollCall->people_failed)
    <p class="rounded-box bg-error px-3 py-2 text-sm font-semibold text-error-content" data-test="people-failed">{{ __('Schüler und Personal konnten nicht geladen werden. Diese Liste enthält nur Besuchende: Schüler und Personal bitte anders erfassen.') }}</p>
@endif
@if ($rollCall->attendance_marked === false)
    <p class="rounded-box bg-warning px-3 py-2 text-sm font-semibold text-warning-content" data-test="attendance-not-marked">{{ __('Heute noch keine Anwesenheit erfasst: alle eingeschriebenen Schüler sind aufgeführt.') }}</p>
@endif
@if ($rollCall->attendance_marked !== null || $rollCall->staff_as_of !== null)
    <p class="text-xs text-base-content/70" data-test="sources-as-of">
        @if ($rollCall->attendance_marked !== null)
            {{ __('Schüleranwesenheit Stand :time', ['time' => $asOf($rollCall->students_as_of)]) }}
        @endif
        @if ($rollCall->attendance_marked !== null && $rollCall->staff_as_of !== null) · @endif
        @if ($rollCall->staff_as_of !== null)
            {{ __('Dienstplan Stand :time', ['time' => $asOf($rollCall->staff_as_of)]) }}
        @endif
    </p>
@endif
