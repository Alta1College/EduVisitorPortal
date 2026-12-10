{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
<div class="grid min-w-0 gap-4" @if ($rollCall->isOpen()) wire:poll.5s @endif>
    <section class="rounded-box border-2 {{ $rollCall->isOpen() ? 'border-error' : 'border-base-300' }} bg-base-100 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-sm text-base-content/70">
                    {{ $rollCall->site->name }} · {{ $kinds[$rollCall->kind] ?? $rollCall->kind }} ·
                    {{ __('gestartet :time', ['time' => $rollCall->started_at->timezone($timezone)->format('d.m.Y H:i')]) }}
                    @if (! $rollCall->isOpen())
                        · {{ __('beendet :time', ['time' => $rollCall->ended_at->timezone($timezone)->format('H:i')]) }}
                    @endif
                </p>
                <p class="text-2xl font-bold {{ $counts['unaccounted'] > 0 ? 'text-error' : 'text-success' }}">
                    {{ trans_choice(':count Person nicht erfasst|:count Personen nicht erfasst', $counts['unaccounted'], ['count' => $counts['unaccounted']]) }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('reception.roll-calls.print', $rollCall) }}" target="_blank" class="btn btn-outline">{{ __('Drucken') }}</a>
                @if ($rollCall->isOpen() && $rollCall->kind === \App\Emergency\RollCall::KIND_DRILL)
                    {{-- Fork: a real emergency during a drill replaces the drill (marks are kept). --}}
                    <button type="button" class="btn btn-error" x-data data-test="escalate"
                            x-on:click="if (confirm(@js(__('Echter Notfall? Die Übung wird beendet und eine Notfall-Anwesenheitskontrolle mit allen aktuell angemeldeten Personen gestartet. Bereits erfasste Personen bleiben erfasst.').($messagesAvailable ? ' '.__('Alle angemeldeten Besucher erhalten sofort eine Notfallnachricht.') : '')))) $wire.escalate()">
                        {{ __('Echter Notfall') }}
                    </button>
                @endif
                @if ($rollCall->isOpen())
                    <button type="button" class="btn btn-neutral" x-data
                            x-on:click="if (confirm(@js(__('Anwesenheitskontrolle beenden? Danach kann nichts mehr geändert werden.')))) $wire.end()">
                        {{ __('Beenden') }}
                    </button>
                @endif
            </div>
        </div>
        @if ($changeRefused)
            <div role="alert" class="alert alert-warning mt-3" data-test="change-refused">{{ __('Diese Anwesenheitskontrolle wurde gerade beendet. Die letzte Änderung wurde nicht gespeichert: bitte in der laufenden Anwesenheitskontrolle erfassen.') }}</div>
        @endif
        @if ($openNow)
            <a href="{{ route('reception.roll-calls.show', $openNow) }}" class="btn btn-error btn-lg mt-3 w-full sm:w-auto" data-test="open-now">
                {{ __('Laufende Anwesenheitskontrolle öffnen') }}
            </a>
        @endif

        {{-- Fork: students and staff (docs/fork/sis-workforce-roll-call.md) --}}
        @if ($hasPeople || $rollCall->people_failed)
            <div class="mt-3 grid gap-1">
                @include('emergency.partials.roll-call-sources')
            </div>
        @endif
        @if ($hasPeople)
            <div role="tablist" class="mt-3 grid grid-cols-3 gap-2" data-test="tabs">
                @foreach (['visitor' => __('Besuchende'), 'student' => __('Schüler'), 'staff' => __('Personal')] as $type => $label)
                    <button type="button" role="tab" aria-selected="{{ $tab === $type ? 'true' : 'false' }}" wire:click="$set('tab', '{{ $type }}')" class="btn btn-sm {{ $tab === $type ? 'btn-primary' : 'btn-outline' }}" data-test="tab-{{ $type }}">
                        <span>{{ $label }}</span>
                        @if ($byType[$type]['unaccounted'] > 0)
                            <span class="badge badge-error badge-sm ml-1">{{ $byType[$type]['unaccounted'] }}</span>
                        @endif
                    </button>
                @endforeach
            </div>
        @endif

        <div class="mt-3 grid grid-cols-3 gap-2 text-center">
            @foreach (['unaccounted' => 'bg-error text-error-content', 'accounted' => 'bg-success text-success-content', 'left_site' => 'bg-base-300'] as $status => $classes)
                <button type="button" wire:click="$set('filter', '{{ $status }}')"
                        class="rounded-box p-2 {{ $classes }} {{ $filter === $status ? 'ring-4 ring-base-content/40' : '' }}">
                    <span class="block text-2xl font-bold">{{ $tabCounts[$status] }}</span>
                    <span class="text-sm">{{ $statusLabels[$status] }}</span>
                </button>
            @endforeach
        </div>
        <div class="mt-3 flex flex-wrap gap-2">
            <button type="button" wire:click="$set('filter', 'all')" class="btn btn-sm {{ $filter === 'all' ? 'btn-primary' : 'btn-ghost' }}">{{ __('Alle anzeigen') }}</button>
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Name suchen') }}" class="input input-bordered input-sm min-w-0 flex-1">
        </div>
        {{-- Fork: emergency message outcomes (docs/fork/emergency-broadcast.md) --}}
        @if ($messagesPending || $nobodyToMessage || $messagesCancelled || $smsSummary || $emailSummary)
            <p class="mt-2 text-xs text-base-content/70" data-test="message-summary">
                @if ($messagesPending)
                    {{ __('Nachrichten werden gesendet …') }}
                @endif
                @if ($nobodyToMessage)
                    {{ __('Keine Notfallnachrichten gesendet: niemand auf der Liste hat eine Handynummer oder E-Mail-Adresse. Nur Besucher erhalten Nachrichten.') }}
                @endif
                @if ($smsSummary)
                    {{ __('SMS: :delivered zugestellt, :sending ausstehend, :failed fehlgeschlagen, :none ohne Handynummer', ['delivered' => $smsSummary['delivered'], 'sending' => $smsSummary['sending'], 'failed' => $smsSummary['failed'], 'none' => $smsSummary['no_mobile']]) }}
                @endif
                @if ($smsSummary && $emailSummary) · @endif
                @if ($emailSummary)
                    {{ __('E-Mail: :sent gesendet, :pending ausstehend, :failed fehlgeschlagen', ['sent' => $emailSummary['sent'], 'pending' => $emailSummary['pending'], 'failed' => $emailSummary['failed']]) }}
                @endif
                @if ($messagesCancelled > 0)
                    · {{ trans_choice(':count Nachricht nicht gesendet, weil die Anwesenheitskontrolle beendet wurde|:count Nachrichten nicht gesendet, weil die Anwesenheitskontrolle beendet wurde', $messagesCancelled, ['count' => $messagesCancelled]) }}
                @endif
            </p>
        @endif
    </section>

    <section class="grid gap-2">
        @if ($tab === 'student' && $groups !== [])
            @if ($rollCall->isOpen())
                <a href="{{ route('reception.roll-calls.groups', $rollCall) }}" class="btn btn-sm btn-ghost justify-self-start">{{ __('Gruppenansicht für Lehrkräfte') }}</a>
            @endif
            @foreach ($groups as $group)
                @include('emergency.partials.roll-call-group-link', ['href' => route('reception.roll-calls.group', [$rollCall, \App\Emergency\Livewire\RollCallGroupPage::routeKey($group['code'])]), 'name' => $group['name'] ?: __('Ohne Gruppe'), 'total' => $group['total'], 'open' => $group['open']])
            @endforeach
        @else
            @forelse ($entries as $entry)
                @include('emergency.partials.roll-call-entry', ['entry' => $entry])
            @empty
                <p class="rounded-box border border-base-300 bg-base-100 p-6 text-center text-base-content/70">{{ __('Niemand in dieser Ansicht.') }}</p>
            @endforelse
        @endif
    </section>

    @if ($rollCall->isOpen() && $tab === 'visitor')
        @if ($lateArrivals !== [])
            <section class="rounded-box border border-info bg-base-100 p-4">
                <h2 class="mb-2 font-semibold">{{ __('Nach dem Start angemeldet') }}</h2>
                @foreach ($lateArrivals as $person)
                    <div wire:key="late-{{ $person['visit_id'] }}-{{ $person['visitor_id'] }}" class="flex items-center justify-between gap-2 border-t border-base-200 py-2 first:border-t-0">
                        <span>{{ trim($person['first_name'].' '.$person['last_name']) }} <span class="text-sm text-base-content/70">{{ $person['checked_in_at']->format('H:i') }}</span></span>
                        <button type="button" wire:click="addLate({{ $person['visit_id'] }}, {{ $person['visitor_id'] }})" class="btn btn-sm btn-info">{{ __('Zur Liste hinzufügen') }}</button>
                    </div>
                @endforeach
            </section>
        @endif

        <section class="rounded-box border border-base-300 bg-base-100 p-4">
            <h2 class="mb-2 font-semibold">{{ __('Person ohne Anmeldung hinzufügen') }}</h2>
            <form wire:submit="addManual" class="flex flex-wrap gap-2">
                <input type="text" wire:model="manualName" placeholder="{{ __('Name') }}" class="input input-bordered min-w-0 flex-1">
                <input type="text" wire:model="manualNote" placeholder="{{ __('Firma oder Notiz (optional)') }}" class="input input-bordered min-w-0 flex-1">
                <button type="submit" class="btn btn-primary">{{ __('Hinzufügen') }}</button>
            </form>
            @error('manualName')<p class="mt-1 text-sm text-error">{{ $message }}</p>@enderror
        </section>
    @endif
</div>
