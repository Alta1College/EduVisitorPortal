{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
<div class="grid min-w-0 gap-4" @if ($rollCall->isOpen()) wire:poll.5s @endif>
    @include('emergency.partials.roll-call-group-header', ['heading' => __('Gruppen')])

    <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Schüler suchen') }}" class="input input-bordered w-full">

    @if ($entries !== null)
        <section class="grid gap-2" data-test="search-results">
            @forelse ($entries as $entry)
                @include('emergency.partials.roll-call-entry', ['entry' => $entry])
            @empty
                <p class="rounded-box border border-base-300 bg-base-100 p-6 text-center text-base-content/70">{{ __('Niemand in dieser Ansicht.') }}</p>
            @endforelse
        </section>
    @else
        @if ($staff !== null && array_sum($staff) > 0)
            <section class="grid gap-2" data-test="staff-link">
                <h2 class="font-semibold">{{ __('Personal') }}</h2>
                @include('emergency.partials.roll-call-group-link', [
                    'href' => route('reception.roll-calls.staff', $rollCall),
                    'name' => __('Personal'),
                    'total' => array_sum($staff),
                    'open' => $staff['unaccounted'],
                ])
            </section>
        @endif

        @if ($myGroups !== [])
            <section class="grid gap-2" data-test="my-groups">
                <h2 class="font-semibold">{{ __('Meine Gruppen') }}</h2>
                @foreach ($myGroups as $group)
                    @include('emergency.partials.roll-call-group-link', ['href' => route('reception.roll-calls.group', [$rollCall, \App\Emergency\Livewire\RollCallGroupPage::routeKey($group['code'])]), 'name' => $group['name'] ?: __('Ohne Gruppe'), 'total' => $group['total'], 'open' => $group['open']])
                @endforeach
            </section>
        @endif

        <section class="grid gap-2" data-test="all-groups">
            <h2 class="font-semibold">{{ __('Alle Gruppen') }}</h2>
            @forelse ($groups as $group)
                @include('emergency.partials.roll-call-group-link', ['href' => route('reception.roll-calls.group', [$rollCall, \App\Emergency\Livewire\RollCallGroupPage::routeKey($group['code'])]), 'name' => $group['name'] ?: __('Ohne Gruppe'), 'total' => $group['total'], 'open' => $group['open']])
            @empty
                <p class="rounded-box border border-base-300 bg-base-100 p-6 text-center text-base-content/70">{{ __('Keine Schüler auf dieser Anwesenheitskontrolle.') }}</p>
            @endforelse
        </section>
    @endif
</div>
