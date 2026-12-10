{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
{{-- One person on a roll call (board and group pages). Needs $entry, $rollCall, $timezone, $statusLabels; optional $signedOut, $smsStatus, $canMark, $showGroup. --}}
@php($canMark = $canMark ?? true)
@php($showGroup = $showGroup ?? true)
<article wire:key="entry-{{ $entry->id }}" class="rounded-box border border-base-300 bg-base-100 p-3" data-test="entry">
    <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="min-w-0">
            <p class="text-lg font-semibold">
                {{ $entry->fullName() }}
                @if (isset($smsStatus[$entry->id]))
                    @php($sms = $smsStatus[$entry->id])
                    <span class="badge badge-sm badge-outline align-middle font-normal {{ ['delivered' => 'badge-success', 'failed' => 'badge-error'][$sms] ?? 'opacity-70' }}" data-test="sms-status">{{ ['sending' => __('SMS wird gesendet'), 'delivered' => __('SMS zugestellt'), 'failed' => __('SMS fehlgeschlagen'), 'no_mobile' => __('Keine Handynummer'), 'cancelled' => __('SMS nicht gesendet')][$sms] }}</span>
                @endif
            </p>
            <p class="text-sm text-base-content/70">
                @switch($entry->person_type)
                    @case('student')
                        {{ collect([$showGroup ? $entry->group_name : null, $entry->year_level ? __('Jahrgang :year', ['year' => $entry->year_level]) : null, ['late' => __('Verspätet'), 'unmarked' => __('Anwesenheit nicht erfasst')][$entry->presence] ?? null])->filter()->implode(' · ') }}
                        @break
                    @case('staff')
                        {{ $entry->presence === 'relief'
                            ? __('Vertretung, angemeldet :time', ['time' => $entry->checked_in_at?->timezone($timezone)->format('H:i') ?? '—'])
                            : __('Dienst ab :time', ['time' => $entry->checked_in_at?->timezone($timezone)->format('H:i') ?? '—']) }}
                        @break
                    @default
                        {{ collect([$entry->visitor_type, $entry->company, $entry->host_name ? __('besucht :host', ['host' => $entry->host_name]) : null, $entry->checked_in_at?->timezone($timezone)->format('H:i')])->filter()->implode(' · ') }}
                @endswitch
            </p>
            @if ($entry->source !== 'snapshot')
                <p class="text-sm font-semibold text-info">{{ $entry->source === 'late' ? __('Nach dem Start angemeldet') : __('Von Hand hinzugefügt') }}</p>
            @endif
            @if (isset($signedOut[$entry->id]))
                <p class="text-sm font-semibold text-warning">{{ __('Abgemeldet um :time', ['time' => $signedOut[$entry->id]]) }}</p>
            @endif
            @foreach ($entry->safety_notes ?? [] as $label => $value)
                <p class="text-sm"><span class="text-base-content/70">{{ $label }}:</span> <strong>{{ $value }}</strong></p>
            @endforeach
        </div>
        <span class="badge {{ ['unaccounted' => 'badge-error', 'accounted' => 'badge-success', 'left_site' => 'badge-ghost'][$entry->status] }}">{{ $statusLabels[$entry->status] }}</span>
    </div>
    @if ($rollCall->isOpen() && $canMark)
        <div class="mt-2 grid grid-cols-3 gap-2">
            <button type="button" wire:click="mark({{ $entry->id }}, 'accounted')" class="btn btn-success {{ $entry->status === 'accounted' ? '' : 'btn-outline' }}">{{ __('Anwesend') }}</button>
            <button type="button" wire:click="mark({{ $entry->id }}, 'left_site')" class="btn {{ $entry->status === 'left_site' ? 'btn-neutral' : 'btn-outline' }}">{{ __('Gegangen') }}</button>
            <button type="button" wire:click="mark({{ $entry->id }}, 'unaccounted')" class="btn btn-error {{ $entry->status === 'unaccounted' ? '' : 'btn-outline' }}">{{ __('Offen') }}</button>
        </div>
    @elseif ($entry->status_changed_at)
        <p class="mt-1 text-xs text-base-content/60">{{ $entry->status_changed_at->timezone($timezone)->format('H:i') }}</p>
    @endif
</article>
