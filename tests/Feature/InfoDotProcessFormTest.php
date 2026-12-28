<?php

namespace Tests\Feature;

use App\Livewire\Forms\Builder;
use App\Livewire\Forms\Index;
use App\Models\Form;
use App\Models\FormsInfoDotWork;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Work contract 0.4.2 in Dot.Forms (actionable workflows W2): a process step in InfoDot becomes one form here, empty or
 * from a built-in template, named after the step, owned by the person the step is given to, in the business. It is
 * finished when the form is published, and InfoDot hears when it is published, taken out of use, archived or deleted.
 */
class InfoDotProcessFormTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const WRITER = '33333333-3333-4333-8333-333333333333';

    private const READER = '44444444-4444-4444-8444-444444444444';

    private FakeHub $hub;

    private Team $team;

    private User $owner;

    private User $writer;

    private string $source;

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

        $this->hub = (new FakeHub)->install();

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $this->team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'name' => 'Northwind', 'infodot_team_uuid' => self::COMPANY]);
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();

        $this->writer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::WRITER]);
        $this->team->users()->attach($this->writer, ['role' => 'editor']);
        $this->writer->forceFill(['current_team_id' => $this->team->id])->save();
        $reader = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::READER]);
        $this->team->users()->attach($reader, ['role' => 'viewer']);

        $this->says(self::OWNER, 'Olu', 'owner');
        $this->says(self::WRITER, 'Thandi', 'editor');
        $this->says(self::READER, 'Ravi', 'viewer');
        $this->source = 'infodot:process-step:'.Str::uuid();
    }

    /** What InfoDot says about a person in Northwind. */
    private function says(string $uuid, string $name, string $role): void
    {
        $this->hub->people[$uuid] = [
            'contract' => 1, 'platform' => 'forms',
            'person' => ['uuid' => $uuid, 'status' => 'active', 'name' => $name, 'email' => Str::lower($name).'@example.test', 'email_verified' => true],
            'active_company_uuid' => self::COMPANY,
            'companies' => [['uuid' => self::COMPANY, 'name' => 'Northwind', 'personal' => false, 'role' => $role, 'infodot_role' => $role === 'owner' ? 'owner' : 'member',
                'access' => ['allowed' => true, 'reason' => null]]],
        ];
    }

    /** @param  array<string, mixed>  $order */
    private function send(string $for = self::OWNER, array $order = [], string $company = self::COMPANY): TestResponse
    {
        $pass = $this->hub->pass(['aud' => 'forms', 'sub' => $for, 'use' => 'on_behalf', 'company' => $company, 'role' => 'owner', 'scope' => 'work.create']);

        return $this->withToken($pass)->postJson('/api/connect/v1/work', array_filter($order + [
            'source' => $this->source,
            'kind' => 'customer-enquiry',
            'title' => 'Take enquiries from the website',
            'instructions' => 'Ask for a name, a way to reply and what they need.',
            'assignee' => self::WRITER,
            'link' => 'https://infodot.test/business/x/processes/runs/1#step-2',
            'context' => 'Answering new customers (step 1)',
        ], fn ($value) => $value !== null));
    }

    private function form(): Form
    {
        return Form::query()->withoutGlobalScope('team')->latest('id')->firstOrFail();
    }

    private function builder(User $user): Testable
    {
        return Livewire::actingAs($user)->test(Builder::class, ['team' => $this->team, 'form' => $this->form()]);
    }

    public function test_a_step_makes_one_draft_form_from_the_template_named_after_the_step(): void
    {
        $first = $this->send()->assertCreated()->assertJson(['source' => $this->source, 'status' => 'open']);
        $this->send()->assertCreated();

        $this->assertSame(1, Form::query()->withoutGlobalScope('team')->count(), 'A step sent twice makes one form.');
        $this->assertSame(1, FormsInfoDotWork::count());

        $form = $this->form();
        $this->assertSame('Take enquiries from the website', $form->title);
        $this->assertSame($this->team->id, $form->team_id, 'Made in the business the step belongs to.');
        $this->assertSame($this->writer->id, $form->user_id, 'It belongs to the person the step is given to.');
        $this->assertFalse($form->is_published, 'A draft: nobody can fill it in until someone publishes it.');
        $this->assertGreaterThan(0, $form->fields()->count(), 'The template\'s questions come with it.');
        $this->assertStringNotContainsString('Ask for a name', (string) $form->description, 'The step\'s instructions are not shown to respondents.');
        $first->assertJson(['ref' => (string) $form->id, 'url' => route('teams.forms.builder', [$this->team->id, $form->id])]);
    }

    public function test_an_empty_form_has_no_questions_yet(): void
    {
        $this->send(order: ['kind' => 'form'])->assertCreated();

        $this->assertSame(0, $this->form()->fields()->count());
        $this->assertSame('Take enquiries from the website', $this->form()->title);
    }

    public function test_publishing_finishes_the_step_and_taking_it_out_of_use_opens_it_again(): void
    {
        // A form changed after its step began reads "started"; with a moving clock the unpublish could
        // land a second later than the step and flip "open" to "started" (flaky on CI, 2026-12-14).
        $this->freezeSecond();
        $this->send()->assertCreated();

        $this->builder($this->writer)
            ->assertSee('This form is a step of a business process in InfoDot: Answering new customers (step 1).')
            ->assertSee('https://infodot.test/business/x/processes/runs/1#step-2', false)->assertSee('Help with this step')->assertSee($this->help(), false)
            ->call('publish');
        app()->terminate();

        $done = end($this->hub->workUpdates);
        $this->assertSame($this->source, $done['source']);
        $this->assertSame('done', $done['status']);
        $this->assertSame(self::WRITER, $done['done_by']);
        $this->assertNotNull($done['done_at']);

        $this->builder($this->writer)->call('unpublish');
        app()->terminate();
        $this->assertSame('open', end($this->hub->workUpdates)['status']);
    }

    public function test_a_form_that_closes_on_its_date_stays_done(): void
    {
        $this->send()->assertCreated();
        $this->builder($this->writer)->call('publish');

        // What the nightly close does: out of use, but it did its job.
        $this->form()->update(['is_published' => false]);

        $pass = $this->hub->pass(['aud' => 'forms', 'scope' => 'work.read']);
        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath("work.{$this->source}.status", 'done');
    }

    public function test_archiving_a_form_that_was_never_published_hands_the_step_back(): void
    {
        $this->send()->assertCreated();

        Livewire::actingAs($this->writer)->test(Index::class, ['team' => $this->team])->call('archiveForm', $this->form()->id);
        app()->terminate();

        $this->assertSame('cancelled', end($this->hub->workUpdates)['status']);
    }

    public function test_deleting_the_form_hands_the_step_back(): void
    {
        $this->send()->assertCreated();

        $this->form()->delete();
        app()->terminate();

        $this->assertSame('cancelled', end($this->hub->workUpdates)['status']);
        $this->assertSame(1, FormsInfoDotWork::count(), 'The step\'s row stays, so the step still reads as cancelled.');
    }

    public function test_refusals_make_nothing(): void
    {
        $this->send(self::READER)->assertStatus(422)->assertJsonPath('reason', 'not_allowed');
        $this->send(order: ['assignee' => self::READER])->assertStatus(422)->assertJsonPath('reason', 'assignee_not_allowed');
        $this->send(order: ['assignee' => '55555555-5555-4555-8555-555555555555'])->assertStatus(422)->assertJsonPath('reason', 'assignee_not_in_company');
        $this->send(order: ['kind' => 'no-such-template'])->assertStatus(422)->assertJsonPath('reason', 'kind_unknown');
        $this->send(company: '99999999-9999-4999-8999-999999999999')->assertStatus(422)->assertJsonPath('reason', 'company_not_here');

        $this->assertSame(0, Form::query()->withoutGlobalScope('team')->count());
        $this->assertSame(0, FormsInfoDotWork::count());
    }

    public function test_with_nobody_named_the_form_belongs_to_whoever_started_the_run(): void
    {
        $this->send(order: ['assignee' => null])->assertCreated();

        $this->assertSame($this->owner->id, $this->form()->user_id);
    }

    public function test_the_status_check_answers_for_this_business_only(): void
    {
        $this->send()->assertCreated();
        $pass = $this->hub->pass(['aud' => 'forms', 'scope' => 'work.read']);

        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath("work.{$this->source}.status", 'open');
        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => '99999999-9999-4999-8999-999999999999', 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath('work', []);
    }

    public function test_only_a_step_from_infodot_has_help(): void
    {
        $this->send()->assertCreated();
        $work = FormsInfoDotWork::where('source', $this->source)->firstOrFail();
        $this->assertSame($this->help(), $work->stepHelpUrl());

        foreach ([['link' => null], ['link' => 'http://infodot.test/x'], ['link' => 'javascript:alert(1)'], ['source' => 'brain:action:'.Str::uuid()]] as $change) {
            $this->assertNull((clone $work)->forceFill($change)->stepHelpUrl());
        }
    }

    private function help(): string
    {
        return 'https://infodot.test/steps/'.Str::afterLast($this->source, ':').'/help';
    }
}
