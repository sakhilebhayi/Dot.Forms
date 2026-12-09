<?php

namespace Tests\Feature;

use App\Models\Form;
use App\Models\FormDelivery;
use App\Models\FormIntegration;
use App\Models\FormSubmission;
use App\Models\Team;
use App\Models\User;
use App\Services\FormSubmissionIntegrationDispatcher;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Knowledge to execution, Phase 3 in Dot.Forms: InfoDot lists the business's forms for someone who may manage them,
 * switches "start a business process on each copy" on and off for one form in that person's name, and each new copy is
 * reported to InfoDot with a reference and a link, never the answers. A refusal from InfoDot is final; an outage is
 * retried.
 */
class InfoDotProcessStartTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const VIEWER = '33333333-3333-4333-8333-333333333333';

    private FakeHub $hub;

    private Team $team;

    private User $owner;

    private Form $form;

    /** What InfoDot answers when told about a copy. */
    private int $infodotStatus = 200;

    /** @var list<array<string, mixed>> */
    private array $toldInfoDot = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'ecosystem.infodot.entitlement_check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'forms',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        // InfoDot's process-starts door, answered before the fake hub's own catch-all.
        Http::fake(function (Request $request) {
            if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/api/connect/v1/process-starts')) {
                $this->toldInfoDot[] = $request->data();

                return Http::response(['started' => 1], $this->infodotStatus);
            }

            return null;
        });
        $this->hub = (new FakeHub)->install();

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $this->team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'name' => 'Northwind', 'infodot_team_uuid' => self::COMPANY]);
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();

        $this->form = Form::query()->create([
            'team_id' => $this->team->id, 'user_id' => $this->owner->id,
            'title' => 'New client enquiry', 'slug' => 'enquiry-'.uniqid(), 'settings' => [], 'is_published' => true,
        ]);
        Form::query()->create(['team_id' => $this->team->id, 'user_id' => $this->owner->id, 'title' => 'Old draft', 'slug' => 'draft-'.uniqid(), 'settings' => [], 'is_published' => false]);
    }

    private function pass(string $person = self::OWNER, string $scope = 'records.read'): string
    {
        return $this->hub->pass(['aud' => 'forms', 'sub' => $person, 'use' => 'on_behalf', 'company' => self::COMPANY, 'role' => 'owner', 'scope' => $scope]);
    }

    private function switchOn(string $person = self::OWNER): TestResponse
    {
        return $this->withToken($this->pass($person, 'starts.manage'))->putJson('/api/connect/v1/process-start/forms/'.$this->form->id);
    }

    private function copy(): FormSubmission
    {
        return FormSubmission::query()->create(['form_id' => $this->form->id, 'submitted_at' => now(), 'data' => ['name' => 'Private answer']]);
    }

    public function test_infodot_lists_the_published_forms_the_person_may_manage(): void
    {
        $this->withToken($this->pass())->getJson('/api/connect/v1/records?type=form')
            ->assertOk()->assertExactJson(['company_uuid' => self::COMPANY, 'records' => [['uuid' => (string) $this->form->id, 'type' => 'form', 'label' => 'New client enquiry']]]);

        $viewer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::VIEWER]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->withToken($this->pass(self::VIEWER))->getJson('/api/connect/v1/records?type=form')->assertOk()->assertJsonPath('records', []);
    }

    public function test_infodot_switches_it_on_and_off_for_one_form(): void
    {
        $this->switchOn()->assertOk()->assertJson(['form' => (string) $this->form->id, 'starts' => true]);
        $this->switchOn()->assertOk();

        $this->assertSame(1, $this->form->integrations()->where('type', FormIntegration::INFODOT_PROCESS)->where('status', 'active')->count());

        $this->withToken($this->pass(self::OWNER, 'starts.manage'))->deleteJson('/api/connect/v1/process-start/forms/'.$this->form->id)->assertOk()->assertJson(['starts' => false]);
        $this->assertSame(0, $this->form->integrations()->count());
    }

    public function test_only_someone_who_may_manage_the_form_can_switch_it_on(): void
    {
        $viewer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::VIEWER]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);

        $this->switchOn(self::VIEWER)->assertForbidden()->assertJson(['error' => 'no_access']);
        $this->withToken($this->pass(self::OWNER, 'records.read'))->putJson('/api/connect/v1/process-start/forms/'.$this->form->id)->assertForbidden();
        $this->withToken($this->pass(self::OWNER, 'starts.manage'))->putJson('/api/connect/v1/process-start/forms/999999')->assertNotFound();

        $this->assertSame(0, $this->form->integrations()->count());
    }

    public function test_each_copy_is_reported_with_a_reference_and_never_the_answers(): void
    {
        $this->switchOn()->assertOk();
        $copy = $this->copy();

        Queue::fake();
        app(FormSubmissionIntegrationDispatcher::class)->dispatch($this->form, $copy);
        $delivery = FormDelivery::query()->where('integration_type', FormIntegration::INFODOT_PROCESS)->firstOrFail();
        app(FormSubmissionIntegrationDispatcher::class)->deliver($delivery);

        $this->assertSame(FormDelivery::SENT, $delivery->fresh()->status);
        $this->assertCount(1, $this->toldInfoDot);
        $told = $this->toldInfoDot[0];
        $this->assertSame(self::COMPANY, $told['company']);
        $this->assertSame((string) $this->form->id, $told['form']);
        $this->assertSame((string) $copy->id, $told['submission']);
        $this->assertStringContainsString('/forms/'.$this->form->id.'/submissions', $told['link']);
        $this->assertStringNotContainsString('Private answer', (string) json_encode($told));
    }

    public function test_a_refusal_from_infodot_is_final_and_an_outage_is_retried(): void
    {
        $this->switchOn()->assertOk();
        Queue::fake();

        $this->infodotStatus = 404;
        app(FormSubmissionIntegrationDispatcher::class)->dispatch($this->form, $first = $this->copy());
        app(FormSubmissionIntegrationDispatcher::class)->deliver(FormDelivery::query()->where('form_submission_id', $first->id)->firstOrFail());
        $this->assertSame(FormDelivery::BLOCKED, FormDelivery::query()->where('form_submission_id', $first->id)->value('status'));

        $this->infodotStatus = 503;
        app(FormSubmissionIntegrationDispatcher::class)->dispatch($this->form, $second = $this->copy());
        try {
            app(FormSubmissionIntegrationDispatcher::class)->deliver(FormDelivery::query()->where('form_submission_id', $second->id)->firstOrFail());
            $this->fail('An outage must throw so the queue retries.');
        } catch (\RuntimeException) {
            $this->assertSame(FormDelivery::FAILED, FormDelivery::query()->where('form_submission_id', $second->id)->value('status'));
        }
    }

    public function test_the_builder_says_copies_start_a_process_in_infodot(): void
    {
        $this->switchOn()->assertOk();

        $this->actingAs($this->owner)->get(route('teams.forms.builder', [$this->team, $this->form]))
            ->assertOk()->assertSee('Each new copy starts a business process in InfoDot');
    }
}
