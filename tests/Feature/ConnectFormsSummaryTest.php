<?php

namespace Tests\Feature;

use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * GET /api/connect/v1/summary: counts of a business's forms and of the responses a person may manage, never a response.
 */
class ConnectFormsSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const VIEWER = '44444444-4444-4444-8444-444444444444';

    private const STRANGER = '55555555-5555-4555-8555-555555555555';

    private FakeHub $hub;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['ecosystem.infodot.entitlement_check' => false, 'dotconnect.enabled' => true, 'dotconnect.platform' => 'forms', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => Str::random(40)]);
        $this->hub = (new FakeHub)->install();

        $owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        $viewer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::VIEWER]);
        $team->users()->attach($viewer, ['role' => 'viewer']);
        User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::STRANGER]);

        $form = Form::query()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'title' => 'Secret enquiry', 'slug' => 'e-'.uniqid(), 'settings' => [], 'is_published' => true]);
        Form::query()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'title' => 'Draft', 'slug' => 'd-'.uniqid(), 'settings' => [], 'is_published' => false]);

        $answer = fn (array $at) => FormSubmission::query()->create($at + ['form_id' => $form->id, 'submitted_at' => now(), 'data' => ['name' => 'Private answer']]);
        $answer([]);
        $answer(['status' => 'new']);
        $answer(['status' => 'in_review', 'assigned_to' => $owner->id]);
        $old = $answer(['status' => 'closed']);
        $old->forceFill(['created_at' => now()->subDays(20)])->save();
    }

    private function ask(string $person, string $use = 'on_behalf')
    {
        $claims = ['aud' => 'forms', 'azp' => 'brain', 'sub' => $use === 'service' ? 'platform:brain' : $person, 'use' => $use, 'role' => 'owner', 'scope' => 'summary.read']
            + ($use === 'service' ? [] : ['company' => self::COMPANY]);

        return $this->withToken($this->hub->pass($claims))->getJson('/api/connect/v1/summary'.($use === 'service' ? '?company='.self::COMPANY : ''));
    }

    public function test_the_owner_gets_counts_and_never_an_answer(): void
    {
        $response = $this->ask(self::OWNER)->assertOk()->assertJsonPath('company_uuid', self::COMPANY);

        $this->assertSame([
            'forms_published' => 1, 'forms_not_published_yet' => 1, 'responses_new' => 2, 'responses_in_review' => 1,
            'responses_open_given_to_this_person' => 1, 'responses_in_the_last_7_days' => 3, 'responses_in_the_last_30_days' => 4,
        ], $response->json('summary'));
        $this->assertStringNotContainsString('Private answer', $response->getContent());
        $this->assertStringNotContainsString('Secret enquiry', $response->getContent());
    }

    public function test_a_viewer_counts_no_responses_and_outsiders_get_nothing(): void
    {
        $this->assertSame(0, $this->ask(self::VIEWER)->assertOk()->json('summary.responses_new'));
        $this->ask(self::STRANGER)->assertNotFound();
        $this->ask(self::OWNER, 'service')->assertNotFound();
    }
}
