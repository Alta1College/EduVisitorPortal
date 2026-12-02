{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
<x-app-layout>
    <x-slot name="header">
        <h1 class="text-4xl font-bold leading-none tracking-tight text-base-content lg:text-5xl">{{ __('Anwesenheitskontrolle') }}</h1>
    </x-slot>

    <livewire:emergency.roll-call-group-page :roll-call="$rollCall" :mode="$mode" :group="$group" />
</x-app-layout>
