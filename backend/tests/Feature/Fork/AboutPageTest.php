<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Tests\Feature\Fork;

use App\Filament\Pages\About;
use App\Models\User;
use App\Support\VisitorPortalPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The About page: product name from branding, tagline, version from config/release.php,
 * licence and attribution, and its link in the admin sidebar footer.
 */
class AboutPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        VisitorPortalPermissions::sync();
    }

    public function test_it_shows_the_configured_name_version_and_licence(): void
    {
        config(['branding.name' => 'Example School Visitors', 'release.version' => '9.8.7', 'release.series' => 'Marri', 'release.title' => 'Donkey Orchid']);

        Livewire::actingAs($this->admin())->test(About::class)
            ->assertOk()
            ->assertSee('Example School Visitors')
            ->assertSee(__('Version :version', ['version' => '9.8.7']))
            ->assertSee('Donkey Orchid')
            ->assertSee(__('Besucher und Sammelplatz: eingeladen und erfasst'))
            ->assertSee('GPL-3.0-or-later')
            ->assertSeeHtml('href="'.config('release.source_url').'"')
            ->assertSee('github.com/Alta1College/EduVisitorPortal')
            ->assertDontSeeHtml('href="https://github.com/P0etInc0de/VisitorPortal"')
            ->assertSee(__('Entwickelt von Simon Grant als Fork von VisitorPortal von Jonathan Läpple und den VisitorPortal-Mitwirkenden.'))
            ->assertSeeHtml(asset('favicon.svg'));
    }

    public function test_the_name_falls_back_when_branding_is_empty(): void
    {
        // No product name in code (rule 10): an empty branding name falls back to APP_NAME.
        config(['branding.name' => '  ', 'app.name' => 'Fallback Portal']);

        Livewire::actingAs($this->admin())->test(About::class)->assertSee('Fallback Portal');
    }

    public function test_the_english_tagline_and_version_come_from_one_place(): void
    {
        app()->setLocale('en');

        Livewire::actingAs($this->admin())->test(About::class)
            ->assertSee('Visitors &amp; Muster Point: invited in, and accounted for', false)
            ->assertSee('Version '.config('release.version'));
    }

    public function test_it_explains_the_purpose_and_the_emergency_features(): void
    {
        app()->setLocale('en');

        Livewire::actingAs($this->admin())->test(About::class)
            ->assertSee('especially multi-campus schools and small school systems')
            ->assertSee('Emergencies and evacuation')
            ->assertSee('A roll call for an evacuation or a drill starts with one tap')
            ->assertSee('does not replace them');
    }

    public function test_admins_see_it_and_the_sidebar_link(): void
    {
        config(['security.mfa.enabled' => false]); // MFA has its own tests; this checks the page itself.

        $this->actingAs($this->admin())->get(About::getUrl())->assertOk()->assertSee(config('release.version'));
        $this->actingAs($this->admin())->get('/admin')->assertSeeHtml('data-test="about-link"');
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get(About::getUrl())->assertRedirect();
        $this->assertGuest();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }
}
