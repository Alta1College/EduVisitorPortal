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

        <p style="font-size: 1.05rem;" data-test="about-purpose">
            {{ __('Eine quelloffene, umfangreiche Plattform für Besucherverwaltung und Anwesenheitskontrollen in Notfällen für Schulen, besonders für Schulen mit mehreren Standorten und kleine Schulverbünde, für die kommerzielle Mehrstandortsysteme oft zu teuer sind. Sie läuft auf der eigenen Infrastruktur der Schule, sodass die Daten der Besucher unter ihrer Kontrolle bleiben.') }}
        </p>

        <div style="display: grid; gap: 1.25rem; width: 100%; text-align: left;">
            @foreach ([
                __('Was es kann') => [
                    __('Besucher melden sich an einem Kiosk oder per QR-Code auf dem eigenen Telefon an und melden sich selbst wieder ab.'),
                    __('Prüfung von Nachweisen zum Kinderschutz und anderer Nachweise (z. B. Arbeitserlaubnis für die Arbeit mit Kindern) vor dem Zutritt.'),
                    __('Gedruckte Besucherausweise und Benachrichtigung der Gastgeber per E-Mail oder Microsoft Teams.'),
                    __('Mehrere Standorte in einer Installation, mit Einstellungen pro Standort.'),
                    __('Datenschutz von Anfang an: Audit-Protokoll, Aufbewahrungsfristen und rollenbasierter Zugriff.'),
                ],
                __('Notfälle und Evakuierung') => [
                    __('Empfang und Wardens sehen jederzeit, wer auf dem Gelände ist.'),
                    __('Eine Anwesenheitskontrolle für eine Evakuierung oder Übung startet mit einem Tippen und listet alle Angemeldeten; Wardens erfassen die Personen am Sammelplatz auf ihrem Telefon.'),
                    __('Notfall-SMS und -E-Mail an alle auf dem Gelände, mit Zustellstatus in der Anwesenheitskontrolle.'),
                    __('Gedruckte Listen bei Strom- oder Netzausfall und ein Bericht über jede Anwesenheitskontrolle.'),
                ],
            ] as $heading => $items)
                <section style="border: 1px solid rgba(128, 128, 128, 0.25); border-radius: 0.75rem; padding: 1rem 1.25rem;" data-test="about-section">
                    <h3 style="font-size: 1.125rem; font-weight: 700; margin-bottom: 0.5rem;">{{ $heading }}</h3>
                    <ul style="list-style: disc; padding-left: 1.25rem; display: grid; gap: 0.35rem;">
                        @foreach ($items as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
            <p style="font-size: 0.9rem; opacity: 0.8;" data-test="about-procedures-note">
                {{ __('Unterstützt die Notfall- und Evakuierungsverfahren der Schule, ersetzt sie aber nicht. Übungen sind die Gelegenheit, den Ablauf mit allen Beteiligten zu testen.') }}
            </p>
        </div>

        <div style="display: grid; gap: 0.75rem; font-size: 0.95rem;">
            <p>
                {{ __('Freie Software unter der GNU General Public License, Version 3 oder neuer (GPL-3.0-or-later).') }}
                <a href="https://www.gnu.org/licenses/gpl-3.0.html" target="_blank" rel="noopener" style="color: var(--primary-600, #2563eb); text-decoration: underline;">{{ __('Lizenztext') }}</a>
            </p>
            <p>
                {{ __('Quellcode') }}:
                <a href="{{ $sourceUrl }}" target="_blank" rel="noopener" style="color: var(--primary-600, #2563eb); text-decoration: underline;" data-test="about-source">{{ preg_replace('#^https?://(www\.)?#', '', $sourceUrl) }}</a>
            </p>
            <p>
                {{ __('Entwickelt von Simon Grant als Fork von VisitorPortal von Jonathan Läpple und den VisitorPortal-Mitwirkenden.') }}
            </p>
        </div>
    </div>
</x-filament-panels::page>
