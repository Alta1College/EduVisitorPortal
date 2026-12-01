<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Filament\Pages;

use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

/**
 * About the product: name, tagline, version and release title, licence and attribution.
 * Open to everyone who can use the admin panel; linked from the sidebar footer.
 */
class About extends Page
{
    protected static ?string $slug = 'about';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.about';

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public function getTitle(): string|Htmlable
    {
        return __('Über :name', ['name' => self::productName()]);
    }

    public static function productName(): string
    {
        return trim((string) config('branding.name')) ?: 'VaMP';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'name' => self::productName(),
            'version' => (string) config('release.version'),
            'series' => (string) config('release.series'),
            'releaseTitle' => (string) config('release.title'),
            'sourceUrl' => (string) config('release.source_url'),
            'upstreamUrl' => (string) config('release.upstream_url'),
        ];
    }
}
