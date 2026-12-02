<?php

namespace Tests\Feature;

use App\Models\Form;
use App\Models\User;
use App\Services\FormIntegrationSync;
use App\Services\FormVersionService;
use App\Support\FormBuilderText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EA-8 (Q-02): the persistence the Livewire builder used to do inline now lives in services, and these tests run them without a
 * component.
 */
class BuilderServicesTest extends TestCase
{
    use RefreshDatabase;

    private function form(User $owner): Form
    {
        return Form::query()->create([
            'team_id' => $owner->currentTeam->id, 'user_id' => $owner->id, 'title' => 'Intake', 'slug' => 'intake-'.uniqid(),
            'settings' => [], 'is_published' => false,
        ]);
    }

    public function test_a_new_address_waits_for_approval_and_a_blank_one_removes_the_integration(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $sync = app(FormIntegrationSync::class);

        $sync->sync($form, ['webhook_url' => 'https://example.com/hook'], $owner->id);
        $row = $form->integrations()->where('type', 'webhook')->first();
        $this->assertSame('pending_approval', $row->status);
        $this->assertSame($owner->id, $row->proposed_by);

        $reviewer = User::factory()->withPersonalTeam()->create();
        $sync->approve($form, 'webhook', $reviewer->id);
        $this->assertSame('active', $row->fresh()->status);
        $this->assertSame($reviewer->id, $row->fresh()->reviewed_by);

        // The same address again does not send it back for review; a changed one does.
        $sync->sync($form, ['webhook_url' => 'https://example.com/hook'], $owner->id);
        $this->assertSame('active', $row->fresh()->status);
        $sync->sync($form, ['webhook_url' => 'https://example.com/other'], $owner->id);
        $this->assertSame('pending_approval', $row->fresh()->status);

        $sync->sync($form, ['webhook_url' => ''], $owner->id);
        $this->assertSame(0, $form->integrations()->count());
    }

    public function test_a_rejection_records_who_and_why_and_only_applies_to_a_pending_row(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $sync = app(FormIntegrationSync::class);
        $sync->sync($form, ['slack_webhook_url' => 'https://example.com/slack'], $owner->id);

        $reviewer = User::factory()->withPersonalTeam()->create();
        $sync->reject($form, 'slack', 'Not our Slack', $reviewer->id);
        $row = $form->integrations()->where('type', 'slack')->first();
        $this->assertSame('rejected', $row->status);
        $this->assertSame('Not our Slack', $row->rejected_reason);

        $sync->approve($form, 'slack', $reviewer->id);
        $this->assertSame('rejected', $row->fresh()->status, 'a decided row cannot be approved without a new proposal');
    }

    public function test_each_snapshot_gets_the_next_version_number(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $versions = app(FormVersionService::class);

        $versions->snapshot($form, $owner->id);
        $versions->snapshot($form->fresh(), $owner->id);

        $this->assertSame([1, 2], $form->versions()->orderBy('version_number')->pluck('version_number')->all());
        $this->assertSame(2, (int) $form->fresh()->current_version);
    }

    public function test_the_css_sanitiser_removes_outside_fetches_and_script_hooks(): void
    {
        $css = '@import url(https://evil.example/x.css); a{background:url(https://evil.example/p.png)} b{width:expression(alert(1))} c{x:javascript:alert(1)} <script>x</script> d{background:url(data:image/png;base64,AAAA)}';
        $clean = FormBuilderText::customCss($css);

        $this->assertStringNotContainsString('evil.example', $clean);
        $this->assertStringNotContainsString('expression', $clean);
        $this->assertStringNotContainsString('javascript', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringContainsString('data:image/png', $clean, 'inline data: images are the only url() that survives');
    }

    public function test_the_answer_key_reader_never_throws_on_bad_json(): void
    {
        $this->assertSame([], FormBuilderText::answerKey(''));
        $this->assertSame([], FormBuilderText::answerKey('{not json'));
        $this->assertSame([], FormBuilderText::answerKey('"a string"'));
        $this->assertSame(['q1' => 'A'], FormBuilderText::answerKey('{"q1":"A"}'));
    }

    public function test_the_share_qr_is_an_inline_svg(): void
    {
        $svg = FormBuilderText::qrSvg('https://forms.infodot.co.za/f/intake');

        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringNotContainsString('<?xml', $svg);
    }
}
