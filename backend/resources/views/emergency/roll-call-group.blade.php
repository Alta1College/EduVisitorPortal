{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
<div class="grid min-w-0 gap-4" @if ($rollCall->isOpen()) wire:poll.5s @endif>
    @include('emergency.partials.roll-call-group-header', ['heading' => $title])

    <p class="text-2xl font-bold {{ $open > 0 ? 'text-error' : 'text-success' }}" data-test="group-progress">
        {{ __(':done von :total erfasst', ['done' => $total - $open, 'total' => $total]) }}
    </p>

    <div class="flex flex-wrap gap-2">
        <a href="{{ route('reception.roll-calls.groups', $rollCall) }}" class="btn btn-sm btn-ghost">← {{ __('Alle Gruppen') }}</a>
        <a href="{{ route('reception.roll-calls.print', ['rollCall' => $rollCall, ...($mode === 'staff' ? ['part' => 'staff'] : ['group' => \App\Emergency\Livewire\RollCallGroupPage::routeKey($group)])]) }}" target="_blank" class="btn btn-sm btn-outline">{{ __('Drucken') }}</a>
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Name suchen') }}" class="input input-bordered input-sm min-w-0 flex-1">
    </div>

    <section class="grid gap-2">
        @forelse ($entries as $entry)
            @include('emergency.partials.roll-call-entry', ['entry' => $entry, 'showGroup' => $mode !== 'group'])
        @empty
            <p class="rounded-box border border-base-300 bg-base-100 p-6 text-center text-base-content/70">{{ __('Niemand in dieser Ansicht.') }}</p>
        @endforelse
    </section>
</div>
