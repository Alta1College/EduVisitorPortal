{{-- SPDX-FileCopyrightText: 2026 Simon Grant --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
{{-- A group (or the staff) with its progress. Needs $href, $name, $total, $open. --}}
<a href="{{ $href }}" class="flex items-center justify-between gap-3 rounded-box border border-base-300 bg-base-100 p-3 hover:border-primary" data-test="group-link">
    <span class="min-w-0">
        <span class="block text-lg font-semibold">{{ $name }}</span>
        <span class="text-sm text-base-content/70">{{ __(':done von :total erfasst', ['done' => $total - $open, 'total' => $total]) }}</span>
    </span>
    <span class="badge {{ $open > 0 ? 'badge-error' : 'badge-success' }}">{{ $open > 0 ? __(':count offen', ['count' => $open]) : __('Fertig') }}</span>
</a>
