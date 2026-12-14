<?php

namespace Tests\Feature;

use App\Livewire\Forms\ApprovalChain;
use App\Livewire\Forms\Builder;
use App\Livewire\Forms\PublicView;
use App\Livewire\Forms\Submissions;
use App\Models\Form;
use App\Models\FormApprovalStep;
use App\Models\FormSubmission;
use App\Models\User;
use App\Notifications\ApprovalOutcomeNotification;
use App\Notifications\ApprovalStepOpenedNotification;
use App\Support\FieldTypes;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Approval chains A3 (docs/programme/APPROVAL_CHAINS_PLAN.md): who hears what. The open step's people hear when it opens
 * (email and in the app; email skipped for anyone who muted the form, the in-app note always), the sender hears the final
 * outcome only where the form turns it on, the desk dashboard counts copies waiting for me, and the InfoDot card carries one
 * item per person with copies at their step. No answer ever leaves Dot.Forms.
 */
class ApprovalChainNoticesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $finance;

    private Form $form;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->manager = $this->member('Sipho Manager');
        $this->finance = $this->member('Lerato Finance');

        $this->form = Form::query()->create([
            'team_id' => $this->owner->currentTeam->id,
            'user_id' => $this->owner->id,
            'title' => 'Purchase request',
            'slug' => 'purchase-'.uniqid(),
            'settings' => [],
            'is_published' => true,
        ]);
        $this->form->fields()->create(['type' => 'text', 'label' => 'Item', 'options' => ['field_key' => 'item'], 'validation_rules' => FieldTypes::storedRules('text'), 'order' => 1]);
        $this->form->fields()->create(['type' => 'email', 'label' => 'Your email', 'options' => ['field_key' => 'email'], 'validation_rules' => FieldTypes::storedRules('email'), 'order' => 2]);
        FormApprovalStep::factory()->create(['form_id' => $this->form->id, 'position' => 1, 'label' => 'Line manager', 'approver_ids' => [$this->manager->id]]);
        FormApprovalStep::factory()->create(['form_id' => $this->form->id, 'position' => 2, 'label' => 'Finance', 'approver_ids' => [$this->finance->id]]);
    }

    private function member(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $this->owner->currentTeam->users()->attach($user, ['role' => 'editor']);
        $user->forceFill(['current_team_id' => $this->owner->currentTeam->id])->save();

        return $user->fresh();
    }

    private function send(string $email = 'thabo@example.com'): FormSubmission
    {
        // A member of the public: nobody signed in from an earlier step of the test.
        $this->app['auth']->forgetGuards();
        [$item, $mail] = $this->form->fields()->orderBy('order')->get()->all();
        Livewire::test(PublicView::class, ['slug' => $this->form->slug])
            ->set('answers.'.$item->id, 'Laptop')->set('answers.'.$mail->id, $email)
            ->call('submit')->assertHasNoErrors();

        return FormSubmission::query()->latest('id')->firstOrFail();
    }

    private function desk(User $as): Testable
    {
        return Livewire::actingAs($as->fresh())->test(Submissions::class, ['team' => $this->owner->currentTeam->fresh(), 'form' => $this->form->fresh()]);
    }

    public function test_the_first_steps_people_hear_when_a_copy_comes_in_and_the_next_step_when_it_opens(): void
    {
        Notification::fake();

        $copy = $this->send();
        Notification::assertSentTo($this->manager, ApprovalStepOpenedNotification::class);
        Notification::assertNotSentTo($this->finance, ApprovalStepOpenedNotification::class);

        $this->desk($this->manager)->call('approveStep', $copy->id);
        Notification::assertSentTo($this->finance, ApprovalStepOpenedNotification::class, function (ApprovalStepOpenedNotification $n, array $channels) {
            $mail = $n->toMail($this->finance);
            $body = implode(' ', array_merge($mail->introLines, $mail->outroLines));

            // The step and the copy number; never an answer.
            return $channels === ['mail', 'database'] && str_contains($mail->subject, 'Finance') && ! str_contains($body, 'Laptop');
        });

        // The last approval opens nothing.
        $this->desk($this->finance)->call('approveStep', $copy->id);
        Notification::assertSentToTimes($this->finance, ApprovalStepOpenedNotification::class, 1);
    }

    public function test_someone_who_muted_the_form_still_sees_it_in_the_app_but_gets_no_email(): void
    {
        Notification::fake();
        DB::table('form_notification_mutes')->insert(['form_id' => $this->form->id, 'user_id' => $this->manager->id, 'created_at' => now()]);

        $this->send();

        Notification::assertSentTo($this->manager, ApprovalStepOpenedNotification::class, fn ($n, array $channels) => $channels === ['database']);
    }

    public function test_people_named_in_place_of_a_leaver_hear_of_the_step(): void
    {
        Notification::fake();
        $copy = $this->send();
        $this->owner->currentTeam->users()->detach($this->manager->id);
        $stand = $this->member('Ayanda Deputy');

        $this->desk($this->owner)->call('replaceStepApprovers', $copy->id, [$stand->id])->assertHasNoErrors();

        Notification::assertSentTo($stand, ApprovalStepOpenedNotification::class);
    }

    public function test_the_sender_hears_the_outcome_only_when_the_form_turns_it_on(): void
    {
        Notification::fake();

        $quiet = $this->send();
        $this->desk($this->manager)->set('rejectReason', 'Get a second quote first.')->call('rejectStep', $quiet->id);
        Notification::assertSentOnDemandTimes(ApprovalOutcomeNotification::class, 0);

        $this->form->forceFill(['settings' => ['approval_outcome_email' => true]])->save();
        $copy = $this->send();
        $this->desk($this->manager)->set('rejectReason', 'Get a second quote first.')->call('rejectStep', $copy->id);

        Notification::assertSentOnDemand(ApprovalOutcomeNotification::class, function (ApprovalOutcomeNotification $n, array $channels, AnonymousNotifiable $to) {
            $mail = $n->toMail($to);
            $body = implode(' ', $mail->introLines);

            return $to->routes['mail'] === 'thabo@example.com'
                && str_contains($mail->subject, 'Not approved')
                && str_contains($body, 'Get a second quote first.')
                && ! str_contains($body, 'Laptop');
        });
    }

    public function test_the_outcome_email_waits_and_is_dropped_if_the_decision_was_undone(): void
    {
        Notification::fake();
        $this->form->forceFill(['settings' => ['approval_outcome_email' => true]])->save();
        $copy = $this->send();
        $this->desk($this->manager)->call('approveStep', $copy->id);
        $this->desk($this->finance)->call('approveStep', $copy->id);

        $sent = null;
        Notification::assertSentOnDemand(ApprovalOutcomeNotification::class, function (ApprovalOutcomeNotification $n) use (&$sent) {
            $sent = $n;

            return true;
        });
        $this->assertNotNull($sent->delay, 'the email waits, so an undo can still stop it');
        $this->assertTrue($sent->shouldSend(new AnonymousNotifiable, 'mail'));

        $this->desk($this->finance)->call('undoStep', $copy->id);
        $this->assertFalse($sent->shouldSend(new AnonymousNotifiable, 'mail'));
    }

    public function test_a_copy_without_an_email_answer_sends_no_outcome(): void
    {
        Notification::fake();
        $this->form->forceFill(['settings' => ['approval_outcome_email' => true]])->save();
        $copy = $this->send('');
        $this->desk($this->manager)->set('rejectReason', 'No budget.')->call('rejectStep', $copy->id);

        Notification::assertSentOnDemandTimes(ApprovalOutcomeNotification::class, 0);
    }

    public function test_the_switch_is_set_in_the_approval_section_and_survives_a_builder_save(): void
    {
        Livewire::actingAs($this->owner)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form])
            ->set('tellSender', true)->call('save')->assertHasNoErrors();
        $this->assertTrue((bool) $this->form->fresh()->settings['approval_outcome_email']);

        Livewire::actingAs($this->owner)->test(Builder::class, ['team' => $this->owner->currentTeam, 'form' => $this->form->fresh()])
            ->call('saveDraft');
        $this->assertTrue((bool) ($this->form->fresh()->settings['approval_outcome_email'] ?? false), 'saving the form keeps the switch');

        // An editor cannot turn it on.
        Livewire::actingAs($this->finance)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form])
            ->set('tellSender', false)->call('save')->assertForbidden();
    }

    public function test_the_dashboard_counts_copies_waiting_for_me_and_links_to_them(): void
    {
        Notification::fake();
        $this->send();
        $this->send();

        $this->actingAs($this->manager)->get('/dashboard')->assertOk()
            ->assertSeeText('2 wait for your approval')
            ->assertSee('show=mine', false);
        $this->actingAs($this->finance)->get('/dashboard')->assertOk()->assertDontSee('wait for your approval');
    }

    public function test_the_infodot_card_gets_one_item_per_person_with_copies_at_their_step(): void
    {
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $reports = [];
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'forms', 'dotconnect.hub' => 'https://hub.test', 'dotconnect.secret' => Str::random(40)]);
        Http::fake(['https://hub.test/api/connect/v1/activity' => function (Request $request) use (&$reports) {
            $reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);
        $this->owner->currentTeam->forceFill(['personal_team' => false, 'infodot_team_uuid' => '66666666-6666-4666-8666-666666666666'])->save();
        $this->manager->forceFill(['infodot_user_uuid' => '77777777-7777-4777-8777-777777777777'])->save();

        $this->send();
        $this->send();
        $this->artisan('forms:report-activity')->assertSuccessful();

        $items = collect($reports[0]['items'])->where('audience', 'person')->values();
        $this->assertCount(1, $items);
        $this->assertSame('77777777-7777-4777-8777-777777777777', $items[0]['person']);
        $this->assertSame('2 copies wait for your approval: Purchase request', $items[0]['title']);
        $this->assertStringContainsString('show=mine', $items[0]['url']);
        $this->assertStringNotContainsString('Laptop', json_encode($reports[0]));
        $this->assertContains('Waiting for approval', collect($reports[0]['summary'])->pluck('label')->all());
    }
}
