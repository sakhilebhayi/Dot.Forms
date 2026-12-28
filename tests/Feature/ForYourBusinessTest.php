<?php

namespace Tests\Feature;

use App\Livewire\Forms\Templates;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\CompanyJourney;
use App\Support\FormTemplates;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Connected template library T5 in Forms: InfoDot sends the company's journey stage, and the templates page shows a few
 * published form templates for that stage first, with the reason. Only for the company in the address, and only when
 * InfoDot gives that company's profile to Forms.
 */
class ForYourBusinessTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private User $user;

    private Team $acme;

    /** @var array<string, mixed>|null */
    private ?array $journey = ['stage' => 'manage', 'stage_name' => 'Manage', 'level' => 3, 'level_name' => 'Running the business'];

    private bool $allowed = true;

    private bool $unreachable = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'forms', 'dotconnect.hub' => 'https://hub.test']);

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = Team::factory()->create(['name' => 'Acme Ltd', 'personal_team' => false, 'user_id' => $this->user->id]);
        $this->acme->forceFill(['infodot_team_uuid' => self::ACME])->save();
        $this->user->forceFill(['current_team_id' => $this->acme->id])->save();

        $this->mock(PersonContext::class, function ($mock) {
            $mock->shouldReceive('company')->andReturnUsing(function (string $person, string $company) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON && $company === self::ACME ? ['uuid' => self::ACME, 'name' => 'Acme Ltd', 'role' => 'owner',
                    'access' => ['allowed' => $this->allowed, 'reason' => $this->allowed ? null : 'not_activated'],
                    ...($this->allowed ? ['profile' => $this->journey === null ? [] : ['journey' => $this->journey]] : [])] : null;
            });
            $mock->shouldReceive('for')->andReturnNull();
        });

        $this->actingAs($this->user);
    }

    private function page(): mixed
    {
        return Livewire::test(Templates::class, ['team' => $this->acme]);
    }

    public function test_the_page_shows_the_templates_for_the_companys_stage_with_the_reason(): void
    {
        $names = array_column(FormTemplates::forStage('manage'), 'name');
        $this->assertCount(3, $names);

        $this->page()
            ->assertSee('For your business')
            ->assertSee('Acme Ltd is in the Manage stage on InfoDot, level 3: Running the business.')
            ->assertSee('These templates are made for running the business well every day.')
            ->assertSeeInOrder(['For your business', ...$names, 'Human resources']);
    }

    public function test_each_stage_brings_published_templates_for_that_stage_alone_first_and_grow_has_one(): void
    {
        foreach (['start', 'manage'] as $stage) {
            $found = FormTemplates::forStage($stage);
            $this->assertNotEmpty($found, $stage);
            foreach ($found as $slug => $template) {
                $this->assertContains($stage, $template['standard']['stages']);
                $this->assertNotNull(FormTemplates::find($slug), 'only published templates');
            }
            $counts = array_map(fn (array $t) => count($t['standard']['stages']), array_values($found));
            $sorted = $counts;
            sort($sorted);
            $this->assertSame($sorted, $counts);
        }

        // One Forms template serves Grow, so a Grow company sees that one and no padding.
        $this->assertSame(['marketing-permission'], array_keys(FormTemplates::forStage('grow')));
        $this->journey = ['stage' => 'grow', 'level' => 6, 'level_name' => 'Growth'];
        $this->page()->assertSee('For your business');
    }

    public function test_no_row_without_a_stage_with_an_unknown_one_or_while_searching(): void
    {
        $this->journey = null;
        $this->page()->assertDontSee('For your business');

        $this->journey = ['stage' => 'elsewhere', 'level' => 9];
        $this->page()->assertDontSee('For your business');

        $this->journey = ['stage' => 'start', 'level' => 1, 'level_name' => 'Foundations'];
        $this->page()->assertSee('For your business')->set('search', 'leave')->assertDontSee('For your business');
    }

    public function test_no_row_for_a_company_infodot_does_not_give_to_forms_or_when_it_cannot_be_reached(): void
    {
        $this->allowed = false;
        $this->assertNull(app(CompanyJourney::class)->for($this->user, $this->acme));
        $this->page()->assertDontSee('For your business');

        $this->allowed = true;
        $this->unreachable = true;
        $this->assertNull(app(CompanyJourney::class)->for($this->user, $this->acme));
        $this->page()->assertDontSee('For your business');
    }

    public function test_no_row_in_your_own_space_or_with_connect_off(): void
    {
        $this->assertNull(app(CompanyJourney::class)->for($this->user, $this->user->personalTeam()));
        Livewire::test(Templates::class, ['team' => $this->user->personalTeam()])->assertDontSee('For your business');

        config(['dotconnect.enabled' => false]);
        $this->assertNull(app(CompanyJourney::class)->for($this->user, $this->acme));
        $this->page()->assertDontSee('For your business');
    }
}
