<?php

namespace Tests\Feature;

use App\Actions\Jetstream\InviteTeamMember;
use App\Jobs\DeliverSubmission;
use App\Livewire\Forms\PublicView;
use App\Livewire\Forms\Submissions;
use App\Livewire\Notifications;
use App\Models\Form;
use App\Models\FormDelivery;
use App\Models\FormSubmission;
use App\Models\FormUserRole;
use App\Models\User;
use App\Notifications\NewFormSubmissionNotification;
use App\Services\FormSubmissionIntegrationDispatcher;
use App\Services\Guardian\Checks\MailCheck;
use App\Support\SsrfGuard;
use App\Support\SubmissionRecipients;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-4: email, notifications and integrations. */
class Ea4CommunicationTest extends TestCase
{
    use RefreshDatabase;

    private function form(User $owner): Form
    {
        $form = Form::query()->create([
            'team_id' => $owner->currentTeam->id, 'user_id' => $owner->id,
            'title' => 'Intake', 'slug' => 'intake-'.uniqid(), 'settings' => [], 'is_published' => true,
        ]);
        $form->fields()->create(['type' => 'text', 'label' => 'Name', 'options' => ['field_key' => 'n'], 'validation_rules' => [], 'order' => 1]);

        return $form->fresh('fields');
    }

    private function member(User $owner, string $role = 'editor'): User
    {
        $user = User::factory()->create();
        $owner->currentTeam->users()->attach($user, ['role' => $role]);

        return $user;
    }

    public function test_the_creator_and_form_editors_hear_about_a_copy_and_muted_people_do_not(): void
    {
        Notification::fake();
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $editor = $this->member($owner);
        $muted = $this->member($owner);
        $outsider = User::factory()->withPersonalTeam()->create();
        foreach ([$editor, $muted, $outsider] as $person) {
            FormUserRole::create(['form_id' => $form->id, 'user_id' => $person->id, 'role' => 'editor']);
        }
        \DB::table('form_notification_mutes')->insert(['form_id' => $form->id, 'user_id' => $muted->id, 'created_at' => now()]);

        Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$form->fields->first()->id, 'Thandi')
            ->call('submit')
            ->assertHasNoErrors();

        Notification::assertSentTo([$owner, $editor], NewFormSubmissionNotification::class);
        Notification::assertNotSentTo([$muted, $outsider], NewFormSubmissionNotification::class);
    }

    public function test_when_the_creator_has_left_the_company_owner_hears(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $creator = $this->member($owner);
        $form = $this->form($owner);
        $form->update(['user_id' => $creator->id]);
        $owner->currentTeam->users()->detach($creator);

        $this->assertSame([$owner->id], SubmissionRecipients::for($form->fresh())->pluck('id')->all());
    }

    public function test_the_email_carries_no_answers_and_links_to_the_copy(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $copy = FormSubmission::query()->create(['form_id' => $form->id, 'submitted_at' => now(), 'data' => [$form->fields->first()->id => 'SECRET-ANSWER']]);

        $notification = new NewFormSubmissionNotification($form, $copy);
        $mail = $notification->toMail($owner);
        $rendered = (string) $mail->render();

        $this->assertSame(['mail', 'database'], $notification->via($owner));
        $this->assertStringNotContainsString('SECRET-ANSWER', $rendered);
        $this->assertStringContainsString('copy='.$copy->id, $mail->actionUrl);
        $this->assertStringContainsString('South Africa time', $rendered);
        $this->assertSame([60, 300, 900, 3600], $notification->backoff());
    }

    public function test_stopping_emails_needs_the_signed_link_and_a_confirmation(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $url = URL::signedRoute('forms.notifications.mute', ['form' => $form->id, 'user' => $owner->id]);

        $this->get($url)->assertOk()->assertSee('Stop these emails');
        $this->assertDatabaseCount('form_notification_mutes', 0); // opening (or a mail scanner) changes nothing

        $this->post($url)->assertOk()->assertSee('STOPPED');
        $this->assertDatabaseHas('form_notification_mutes', ['form_id' => $form->id, 'user_id' => $owner->id]);

        $this->get(route('forms.notifications.mute', ['form' => $form->id, 'user' => $owner->id]))->assertForbidden();
    }

    public function test_the_notification_list_marks_read(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $copy = FormSubmission::query()->create(['form_id' => $form->id, 'submitted_at' => now(), 'data' => []]);
        $owner->notifyNow(new NewFormSubmissionNotification($form, $copy), ['database']);

        $this->actingAs($owner);
        Livewire::test(Notifications::class)
            ->assertSee('1 unread')
            ->assertSee('Intake')
            ->call('markAllRead')
            ->assertSee('0 unread');
    }

    public function test_the_desk_opens_the_copy_a_notification_links_to(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $copy = FormSubmission::query()->create(['form_id' => $form->id, 'submitted_at' => now(), 'data' => [$form->fields->first()->id => 'Linked']]);

        $this->actingAs($owner);
        Livewire::withQueryParams(['copy' => $copy->id])
            ->test(Submissions::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->assertSet('showDetailModal', true);
    }

    public function test_deliveries_are_queued_logged_signed_and_retried(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $integration = $form->integrations()->create(['type' => 'webhook', 'url' => 'https://1.1.1.1/hook', 'status' => 'active', 'proposed_by' => $owner->id]);
        $copy = FormSubmission::query()->create(['form_id' => $form->id, 'submitted_at' => now(), 'data' => []]);

        Queue::fake();
        app(FormSubmissionIntegrationDispatcher::class)->dispatch($form, $copy);
        Queue::assertPushed(DeliverSubmission::class);
        $delivery = FormDelivery::query()->firstOrFail();
        $this->assertSame(FormDelivery::PENDING, $delivery->status);

        // A failing endpoint: recorded, and thrown so the queue retries it.
        Http::fake(['1.1.1.1/*' => Http::sequence()->push('nope', 500)->push('ok', 200)]);
        try {
            app(FormSubmissionIntegrationDispatcher::class)->deliver($delivery);
            $this->fail('a failed delivery must throw for a retry');
        } catch (\RuntimeException) {
            $this->assertSame(FormDelivery::FAILED, $delivery->fresh()->status);
        }

        app(FormSubmissionIntegrationDispatcher::class)->deliver($delivery->fresh());
        $this->assertSame(FormDelivery::SENT, $delivery->fresh()->status);
        $this->assertSame(2, $delivery->fresh()->attempts);

        Http::assertSent(function ($request) use ($integration) {
            $expected = 'v1='.hash_hmac('sha256', $request->header('X-DotForms-Timestamp')[0].'.'.$request->body(), $integration->fresh()->signing_secret);

            return $request->header('X-DotForms-Signature')[0] === $expected;
        });
    }

    public function test_a_switched_off_or_private_target_is_blocked_not_retried(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $form->integrations()->create(['type' => 'webhook', 'url' => 'https://100.64.0.5/hook', 'status' => 'active', 'proposed_by' => $owner->id]);
        $copy = FormSubmission::query()->create(['form_id' => $form->id, 'submitted_at' => now(), 'data' => []]);
        $delivery = FormDelivery::query()->create(['form_id' => $form->id, 'form_submission_id' => $copy->id, 'integration_type' => 'webhook']);

        Http::fake();
        app(FormSubmissionIntegrationDispatcher::class)->deliver($delivery);

        $this->assertSame(FormDelivery::BLOCKED, $delivery->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_the_ssrf_guard_refuses_special_use_ranges(): void
    {
        foreach (['100.64.1.1', '198.18.0.1', '192.0.0.8', '2002:7f00:1::1', '64:ff9b::7f00:1', '127.0.0.1', '10.0.0.1'] as $ip) {
            $this->assertFalse(SsrfGuard::isPublicIp($ip), $ip);
        }
        $this->assertTrue(SsrfGuard::isPublicIp('1.1.1.1'));
        $this->assertSame(['host' => '1.1.1.1', 'port' => 443, 'ip' => '1.1.1.1'], SsrfGuard::pinnedTarget('https://1.1.1.1/x'));
    }

    public function test_the_mail_check_flags_a_mailer_nobody_receives(): void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => 'log', 'mail.from.address' => 'no-reply@infodot.co.za']);
        $this->assertSame('critical', app(MailCheck::class)->run()->status());

        config(['mail.default' => 'smtp']);
        $this->assertSame('healthy', app(MailCheck::class)->run()->status());
    }

    public function test_a_null_sender_in_the_env_falls_back_to_a_real_address(): void
    {
        [$env, $server] = [$_ENV['MAIL_FROM_ADDRESS'] ?? null, $_SERVER['MAIL_FROM_ADDRESS'] ?? null];
        $_ENV['MAIL_FROM_ADDRESS'] = $_SERVER['MAIL_FROM_ADDRESS'] = 'null';
        $config = require config_path('mail.php');
        foreach (['_ENV' => $env, '_SERVER' => $server] as $global => $previous) {
            if ($previous === null) {
                unset($GLOBALS[$global]['MAIL_FROM_ADDRESS']);
            } else {
                $GLOBALS[$global]['MAIL_FROM_ADDRESS'] = $previous;
            }
        }

        $this->assertSame('no-reply@infodot.co.za', $config['from']['address']);
    }

    public function test_an_invitation_whose_email_fails_is_withdrawn(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        try {
            app(InviteTeamMember::class)->invite($owner, $owner->currentTeam, 'new@example.test', 'editor');
            $this->fail('expected a validation error');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->errors());
        }

        $this->assertSame(0, $owner->currentTeam->teamInvitations()->count());
    }
}
