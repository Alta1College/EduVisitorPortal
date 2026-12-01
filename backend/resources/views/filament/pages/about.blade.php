{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
<x-filament-panels::page>
    <div style="display: flex; flex-direction: column; align-items: center; gap: 1.25rem; text-align: center; max-width: 40rem; margin: 0 auto;">
        <img src="{{ asset('favicon.svg') }}" alt="" width="176" height="176" style="width: 176px; height: 176px;" data-test="about-logo">

        <div>
            <h2 style="font-size: 2.25rem; font-weight: 800; line-height: 1.1;" data-test="about-name">{{ $name }}</h2>
            <p style="margin-top: 0.5rem; font-size: 1.125rem; opacity: 0.8;">{{ __('Besucher und Sammelplatz: eingeladen und erfasst') }}</p>
        </div>

        <p data-test="about-version">
            {{ __('Version :version', ['version' => $version]) }}
            @if ($series !== '' && $releaseTitle !== '')
                · {{ __(':series „:title“', ['series' => $series, 'title' => $releaseTitle]) }}
            @endif
        </p>

        <div style="display: grid; gap: 0.75rem; font-size: 0.95rem;">
            <p>
                {{ __('Freie Software unter der GNU General Public License, Version 3 oder neuer (GPL-3.0-or-later).') }}
                <a href="https://www.gnu.org/licenses/gpl-3.0.html" target="_blank" rel="noopener" style="color: var(--primary-600, #2563eb); text-decoration: underline;">{{ __('Lizenztext') }}</a>
            </p>
            <p>
                <a href="{{ $sourceUrl }}" target="_blank" rel="noopener" style="color: var(--primary-600, #2563eb); text-decoration: underline;">{{ __('Quellcode') }}</a>
            </p>
            <p>
                {{ __('Entwickelt von Simon Grant als Fork von VisitorPortal von Jonathan Läpple und den VisitorPortal-Mitwirkenden.') }}
                <a href="{{ $upstreamUrl }}" target="_blank" rel="noopener" style="color: var(--primary-600, #2563eb); text-decoration: underline;">P0etInc0de/VisitorPortal</a>
            </p>
        </div>
    </div>
</x-filament-panels::page>
