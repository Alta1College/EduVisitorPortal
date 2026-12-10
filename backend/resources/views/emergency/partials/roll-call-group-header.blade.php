{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
{{-- Header of the group pages. Needs $rollCall, $timezone, $kinds, $heading, $canRun, $openNow. --}}
<section class="rounded-box border-2 {{ $rollCall->isOpen() ? 'border-error' : 'border-base-300' }} bg-base-100 p-4">
    <p class="text-sm text-base-content/70">
        {{ $rollCall->site->name }} · {{ $kinds[$rollCall->kind] ?? $rollCall->kind }} ·
        {{ __('gestartet :time', ['time' => $rollCall->started_at->timezone($timezone)->format('d.m.Y H:i')]) }}
        @if (! $rollCall->isOpen())
            · {{ __('beendet :time', ['time' => $rollCall->ended_at->timezone($timezone)->format('H:i')]) }}
        @endif
    </p>
    <h2 class="text-2xl font-bold">{{ $heading }}</h2>
    <div class="mt-2 grid gap-1">
        @include('emergency.partials.roll-call-sources')
    </div>
    @if ($changeRefused)
        <div role="alert" class="alert alert-warning mt-3" data-test="change-refused">{{ __('Diese Anwesenheitskontrolle wurde gerade beendet. Die letzte Änderung wurde nicht gespeichert: bitte in der laufenden Anwesenheitskontrolle erfassen.') }}</div>
    @endif
    @if ($openNow)
        <a href="{{ route('reception.roll-calls.groups', $openNow) }}" class="btn btn-error btn-lg mt-3 w-full sm:w-auto" data-test="open-now">{{ __('Laufende Anwesenheitskontrolle öffnen') }}</a>
    @endif
    @if ($canRun)
        <a href="{{ route('reception.roll-calls.show', $rollCall) }}" class="btn btn-sm btn-ghost mt-2">{{ __('Zur Übersicht') }}</a>
    @endif
</section>
