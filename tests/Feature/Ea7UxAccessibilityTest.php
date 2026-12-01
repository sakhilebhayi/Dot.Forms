<?php

namespace Tests\Feature;

use App\Livewire\Forms\Index;
use App\Livewire\Forms\PublicView;
use App\Livewire\Forms\Templates;
use App\Models\Form;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-7 (UX and accessibility): the Jetstream pages in the Carbon Book, SSO-only accounts without dead-end forms, contrast
 * fixed at the source tokens, a title on every page, distinct names for repeated buttons, no layout-property transitions and
 * the keyboard alternatives for the complex fields. The browser half (axe, keyboard walk, embeds) is scripts/a11y/sweep.mjs.
 */
class Ea7UxAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Team} */
    private function company(): array
    {
        $owner = User::factory()->withPersonalTeam()->create(['name' => 'Ayesha Dlamini']);
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme Ltd', 'personal_team' => false]);
        $owner->forceFill(['current_team_id' => $team->id])->save();

        return [$owner->fresh(), $team];
    }

    private function css(): string
    {
        return file_get_contents(base_path('resources/css/carbon.css'));
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channels = array_map(fn ($i) => hexdec(substr($hex, $i, 2)) / 255, [0, 2, 4]);
        [$r, $g, $b] = array_map(fn ($c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $channels);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    private function contrast(string $a, string $b): float
    {
        [$x, $y] = [$this->luminance($a), $this->luminance($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /** @return array<string, string> the custom properties of one :root block (light or dark) */
    private function tokens(bool $dark): array
    {
        $css = $this->css();
        $block = $dark
            ? (preg_match('/:root:not\(\[data-theme="light"\]\) \{(.*?)\}/s', $css, $m) ? $m[1] : '')
            : (preg_match('/:root \{(.*?)\}/s', $css, $m) ? $m[1] : '');
        preg_match_all('/(--cb-[a-z0-9-]+):\s*(#[0-9a-fA-F]{6})/', $block, $all, PREG_SET_ORDER);

        return array_column($all, 2, 1);
    }

    // ---- U-01: the team and profile pages ----

    public function test_the_company_page_is_a_carbon_book_page_with_distinct_names_and_no_remote_avatars(): void
    {
        [$owner, $team] = $this->company();
        $colleague = User::factory()->create(['name' => 'Thandi Mokoena']);
        $team->users()->attach($colleague, ['role' => 'editor']);

        $html = $this->actingAs($owner)->get(route('teams.show', $team))->assertOk()->getContent();

        $this->assertStringContainsString('cb-leaf', $html);
        $this->assertStringContainsString('<title>Company settings · Dot.Forms</title>', $html);
        $this->assertStringContainsString('aria-label="Remove Thandi Mokoena from the company"', $html);
        $this->assertStringContainsString('aria-label="Change the role of Thandi Mokoena, now Editor"', $html);
        $this->assertStringNotContainsString('ui-avatars.com', $html, 'no request to a third party with a name in it');
        $this->assertStringNotContainsString('background: white', $html);
        $this->assertStringNotContainsString('#f1c62e', $html, 'the yellow Jetstream button is gone');
    }

    public function test_a_local_account_keeps_its_password_two_step_and_deletion_leaves(): void
    {
        [$owner] = $this->company();
        config(['dotsso.enabled' => false]);

        $this->actingAs($owner)->get(route('profile.show'))
            ->assertOk()
            ->assertSee('Password')
            ->assertSee('Two-step sign-in')
            ->assertSee('Signed-in browsers')
            ->assertSee('Delete account')
            ->assertDontSee('Manage sign-in on InfoDot');
    }

    public function test_an_sso_only_account_sees_no_password_two_step_sessions_or_deletion_forms(): void
    {
        [$owner] = $this->company();
        config(['dotsso.enabled' => true, 'dotsso.allow_local_login' => false]);

        $html = $this->actingAs($owner)->get(route('profile.show'))->assertOk()->getContent();

        $this->assertStringContainsString('Manage sign-in on InfoDot', $html);
        $this->assertStringContainsString('<title>Account · Dot.Forms</title>', $html);
        foreach (['Current password', 'New password', 'Two-step sign-in', 'Signed-in browsers', 'Delete account', 'Enter your password'] as $dead) {
            $this->assertStringNotContainsString($dead, $html, "{$dead} is a dead end for an account with no local password");
        }
        // The email is the sign-in: shown, not editable.
        $this->assertMatchesRegularExpression('/<input[^>]*id="email"[^>]*disabled|<input[^>]*disabled[^>]*id="email"/', $html);
    }

    public function test_the_jetstream_views_and_form_parts_carry_no_inline_styles_or_handlers(): void
    {
        $files = array_merge(
            glob(resource_path('views/teams/*.blade.php')),
            glob(resource_path('views/profile/*.blade.php')),
            array_map(fn ($n) => resource_path("views/components/{$n}.blade.php"), [
                'button', 'secondary-button', 'danger-button', 'input', 'label', 'input-error', 'checkbox', 'form-section',
                'action-section', 'section-title', 'action-message', 'modal', 'dialog-modal', 'confirmation-modal',
                'confirms-password', 'validation-errors', 'monogram',
            ]),
        );

        foreach ($files as $file) {
            $source = file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\sstyle="/', $source, basename($file).' has an inline style attribute');
            $this->assertDoesNotMatchRegularExpression('/\son(mouseover|mouseout|focus|blur|click)="/i', $source, basename($file).' has an inline event handler');
        }
    }

    // ---- A-01: contrast at the source tokens ----

    public function test_the_text_tokens_pass_aa_on_every_surface_in_both_themes(): void
    {
        foreach ([false, true] as $dark) {
            $t = $this->tokens($dark);
            foreach (['--cb-ink', '--cb-muted', '--cb-carbon', '--cb-carbon-ink', '--cb-stamp-red', '--cb-stamp-green'] as $text) {
                foreach (['--cb-paper', '--cb-sheet', '--cb-sheet-2'] as $surface) {
                    $this->assertGreaterThanOrEqual(4.5, $this->contrast($t[$text], $t[$surface]), ($dark ? 'dark ' : 'light ')."{$text} on {$surface}");
                }
            }
            $this->assertGreaterThanOrEqual(4.5, $this->contrast($t['--cb-carbon-ink'], $t['--cb-carbon-wash']), ($dark ? 'dark ' : 'light ').'carbon-ink on carbon-wash');
        }
    }

    public function test_the_red_that_links_the_legal_and_landing_pages_passes_on_their_paper(): void
    {
        foreach (['layouts/guest', 'welcome'] as $view) {
            preg_match('/--red:\s*(#[0-9a-f]{6})/i', file_get_contents(resource_path("views/{$view}.blade.php")), $m);
            $this->assertGreaterThanOrEqual(4.5, $this->contrast($m[1], '#f1e7cd'), "{$view}: --red on the paper-deep sheet the legal text sits on");
            $this->assertGreaterThanOrEqual(4.5, $this->contrast($m[1], '#fbf6ea'), "{$view}: --red on the paper");
        }
    }

    public function test_marks_on_the_documents_paper_read_the_documents_tokens_not_the_apps(): void
    {
        $css = $this->css();
        // The public document stays light paper in dark mode, so the app's dark-mode blue and grey must not paint onto it.
        $this->assertMatchesRegularExpression('/\.cb-ranking__row \.cb-serial \{ color: var\(--cbd-accent/', $css);
        $this->assertMatchesRegularExpression('/\.cb-el__break \{[^}]*color: var\(--cbd-muted/', $css);
        $this->assertMatchesRegularExpression('/\.cb-doc--midnight \.cb-req/', $css);
    }

    // ---- U-04: no layout transitions ----

    public function test_nothing_animates_a_layout_property(): void
    {
        foreach (['carbon.css', 'signed-in.css'] as $file) {
            $css = file_get_contents(resource_path("css/{$file}"));
            preg_match_all('/transition(?:-property)?\s*:\s*([^;}]+)/', $css, $all);
            foreach ($all[1] as $value) {
                $this->assertDoesNotMatchRegularExpression('/\b(width|height|max-width|min-width|max-height|margin|padding|top|left|right|bottom|all)\b/', $value, "{$file} animates a layout property: {$value}");
            }
        }
        $this->assertStringContainsString('transform: scaleX(0)', $this->css());
    }

    public function test_the_progress_bar_is_driven_by_transform(): void
    {
        $view = file_get_contents(resource_path('views/livewire/forms/public-view.blade.php'));
        $this->assertSame(2, substr_count($view, 'scaleX('));
        $this->assertStringNotContainsString("'width: ' +", $view);
    }

    // ---- U-02 and titles ----

    public function test_the_public_form_names_itself_in_the_title(): void
    {
        [$owner, $team] = $this->company();
        $form = Form::withoutTeamScope()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'title' => 'Site visit sign-off', 'slug' => 'site-visit', 'is_published' => true]);

        $this->get(route('forms.public', $form->slug))->assertOk()->assertSee('<title>Site visit sign-off · Dot.Forms</title>', false);
    }

    public function test_every_signed_in_page_names_itself(): void
    {
        [$owner, $team] = $this->company();
        $form = Form::withoutTeamScope()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'title' => 'Incident report', 'slug' => 'incident', 'is_published' => true]);
        $this->actingAs($owner);

        $expect = [
            route('dashboard') => 'The desk',
            route('teams.forms', $team) => 'The book',
            route('teams.forms.templates', $team) => 'Master templates',
            route('teams.forms.builder', [$team, $form]) => 'The press · Incident report',
            route('teams.forms.submissions', [$team, $form]) => 'Copies · Incident report',
            route('notifications') => 'Notifications',
            route('dashboard.analytics') => 'Tallies',
        ];
        foreach ($expect as $url => $title) {
            $this->get($url)->assertOk()->assertSee("<title>{$title} · Dot.Forms</title>", false);
        }
    }

    // ---- A-04: repeated buttons ----

    public function test_template_buttons_are_named_for_their_template(): void
    {
        [$owner, $team] = $this->company();

        $html = Livewire::actingAs($owner)->test(Templates::class, ['team' => $team])->html();

        preg_match_all('/aria-label="(Use it: the [^"]+ template)"/', $html, $m);
        $this->assertGreaterThan(5, count($m[1]));
        $this->assertSame($m[1], array_values(array_unique($m[1])), 'no two "Use it" buttons share a name');
    }

    public function test_the_register_buttons_name_their_form(): void
    {
        [$owner, $team] = $this->company();
        foreach (['Alpha', 'Beta'] as $i => $title) {
            Form::withoutTeamScope()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'title' => $title, 'slug' => 'f-'.$i, 'is_published' => true]);
        }

        Livewire::actingAs($owner)->test(Index::class, ['team' => $team])
            ->assertSeeHtml('aria-label="Delete Alpha"')
            ->assertSeeHtml('aria-label="Delete Beta"')
            ->assertSeeHtml('aria-label="Open the master of Alpha"')
            ->assertSeeHtml('aria-label="Duplicate Beta"');
    }

    // ---- A-03: the builder and the complex fields ----

    public function test_the_builder_can_be_walked_and_heard_by_keyboard(): void
    {
        [$owner, $team] = $this->company();
        $form = Form::withoutTeamScope()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'title' => 'Walk', 'slug' => 'walk', 'is_published' => false]);
        $form->fields()->create(['type' => 'text', 'label' => 'Your name', 'options' => [], 'validation_rules' => [], 'order' => 1]);
        $form->fields()->create(['type' => 'text', 'label' => 'Your town', 'options' => [], 'validation_rules' => [], 'order' => 2]);

        $html = $this->actingAs($owner)->get(route('teams.forms.builder', [$team, $form]))->assertOk()->getContent();

        $this->assertStringContainsString('Skip the type tray and go to the sheet', $html);
        $this->assertStringContainsString('aria-label="Insert an element before element 1"', $html);
        $this->assertStringContainsString('aria-label="Insert an element before element 2"', $html);
        $this->assertStringContainsString('aria-pressed="false"', $html);
        $this->assertStringContainsString('role="status" aria-live="polite" x-text="said"', $html);
        $this->assertStringContainsString('keydown.space.self.prevent', $html);
        $this->assertStringContainsString('aria-label="Preview, opens in a new tab"', $html);
        $this->assertStringContainsString('id="fb-props"', $html);
    }

    public function test_ranking_matrix_and_signature_have_keyboard_and_screen_reader_routes(): void
    {
        [$owner, $team] = $this->company();
        $form = Form::withoutTeamScope()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'title' => 'Complex', 'slug' => 'complex', 'is_published' => true]);
        $form->fields()->create(['type' => 'ranking', 'label' => 'Priorities', 'options' => ['choices' => ['Cost', 'Time']], 'validation_rules' => [], 'order' => 1]);
        $form->fields()->create(['type' => 'matrix', 'label' => 'Service', 'options' => ['choices' => ['Good', 'Poor'], 'rows' => ['Speed']], 'validation_rules' => [], 'order' => 2]);
        $form->fields()->create(['type' => 'signature', 'label' => 'Sign', 'options' => [], 'validation_rules' => [], 'order' => 3]);

        $html = Livewire::test(PublicView::class, ['slug' => 'complex'])->html();

        // ranking: each button names its item, a move is announced
        $this->assertStringContainsString(':aria-label="\'Move \' + item + \' up\'"', $html);
        $this->assertStringContainsString("' is now number '", $html);
        $this->assertStringContainsString('role="status" aria-live="polite" x-text="said"', $html);
        // matrix: header cells are scoped
        $this->assertStringContainsString('<th scope="col">Good</th>', $html);
        $this->assertStringContainsString('<th scope="row">Speed</th>', $html);
        // signature: a typed alternative, and the canvas is named
        $this->assertMatchesRegularExpression('/<input id="field-\d+-typed" type="text"/', $html);
        $this->assertStringContainsString('Or type your full name to sign', $html);
        $this->assertStringContainsString('signature box', $html);
    }

    public function test_the_forget_my_answers_control_parses_as_an_expression(): void
    {
        [$owner, $team] = $this->company();
        Form::withoutTeamScope()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'title' => 'Draft', 'slug' => 'draft', 'is_published' => true]);

        $html = Livewire::test(PublicView::class, ['slug' => 'draft'])->html();

        // Alpine wraps an attribute in "return (...)": a bare try { } is a syntax error that stopped the whole page's scripts.
        $this->assertStringNotContainsString('x-on:click="try {', $html);
        $this->assertStringContainsString('x-on:click="(() => { try {', $html);
    }

    // ---- A-02: the gate ----

    public function test_the_accessibility_sweep_gates_the_pipeline(): void
    {
        $ci = file_get_contents(base_path('.github/workflows/ci.yml'));

        $this->assertStringContainsString('scripts/a11y/ci.sh', $ci);
        $this->assertMatchesRegularExpression('/needs: \[tests, assets, a11y,/', $ci);
        $this->assertStringContainsString('needs.a11y.result }}" = "success"', $ci);

        $sweep = file_get_contents(base_path('scripts/a11y/sweep.mjs'));
        $this->assertStringContainsString("['moderate', 'serious', 'critical']", $sweep);
        $this->assertStringContainsString('waitForFunction', $sweep);
        $this->assertStringContainsString("['desktop', 1440, 900], ['tablet', 768, 1024], ['phone', 375, 812]", $sweep);
        $this->assertStringContainsString("['light', 'dark']", $sweep);
        $this->assertSame([], array_filter([preg_match('/const ALLOW = \[\];/', $sweep) ? null : 'ALLOW is not empty']));
    }
}
