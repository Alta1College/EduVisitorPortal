{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
<x-app-layout>
    <x-slot name="header">
        <h1 class="text-4xl font-bold leading-none tracking-tight text-base-content lg:text-5xl">{{ __('Anwesenheitskontrolle') }}</h1>
    </x-slot>

    <div class="grid gap-3" data-test="roll-call-mine">
        @forelse ($rollCalls as $rollCall)
            <a href="{{ route('reception.roll-calls.groups', $rollCall) }}" class="btn btn-error btn-lg justify-start">
                {{ $rollCall->site->name }} · {{ $kinds[$rollCall->kind] ?? $rollCall->kind }}
            </a>
        @empty
            <p class="rounded-box border border-base-300 bg-base-100 p-6 text-center text-base-content/70">{{ __('An Ihren Standorten läuft gerade keine Anwesenheitskontrolle.') }}</p>
        @endforelse
    </div>
</x-app-layout>
