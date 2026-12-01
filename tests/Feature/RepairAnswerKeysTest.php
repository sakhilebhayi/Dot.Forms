<?php

namespace Tests\Feature;

use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** EA-1 (F-01): the repair re-attaches answers detached by the old delete-and-recreate save. */
class RepairAnswerKeysTest extends TestCase
{
    use RefreshDatabase;

    /** What the pre-EA-1 builder did on every save: delete every field, recreate in order, snapshot without ids. */
    private function oldSave(Form $form, array $fields): array
    {
        $form->fields()->delete();
        $ids = [];
        foreach ($fields as $i => [$type, $label, $key]) {
            $ids[$key] = $form->fields()->create([
                'type' => $type, 'label' => $label, 'options' => ['field_key' => $key],
                'validation_rules' => [], 'order' => $i + 1,
            ])->id;
        }

        $form->versions()->create([
            'version_number' => (int) $form->versions()->max('version_number') + 1,
            'title' => $form->title,
            'settings' => [],
            'fields_snapshot' => collect($fields)->map(fn ($f, $i) => [
                'type' => $f[0], 'label' => $f[1], 'placeholder' => null,
                'options' => ['field_key' => $f[2]], 'validation_rules' => [], 'order' => $i + 1,
            ])->all(),
        ]);

        return $ids;
    }

    private function form(): Form
    {
        $owner = User::factory()->withPersonalTeam()->create();

        return Form::query()->create([
            'team_id' => $owner->currentTeam->id, 'user_id' => $owner->id,
            'title' => 'Old', 'slug' => 'old-'.uniqid(), 'settings' => [], 'is_published' => true,
        ]);
    }

    public function test_dry_run_changes_nothing_and_apply_reattaches(): void
    {
        Storage::fake('local');
        $form = $this->form();
        $layout = [['heading', 'Intro', 'h'], ['text', 'Name', 'name'], ['page_break', '', 'pb'], ['email', 'Email', 'email']];

        $this->travel(-3)->days();
        $v1 = $this->oldSave($form, $layout);
        $this->travel(1)->days();
        // The answer to the heading slot never exists; name and email were answered.
        $copy = FormSubmission::query()->create([
            'form_id' => $form->id, 'submitted_at' => now(),
            'data' => [$v1['name'] => 'Thandi', $v1['email'] => 't@example.test'],
        ]);
        $this->travel(1)->days();
        $now = $this->oldSave($form, $layout); // an edit: every id changed
        $this->travelBack();

        $this->artisan('forms:repair-answer-keys')->assertSuccessful();
        $this->assertSame([$v1['name'] => 'Thandi', $v1['email'] => 't@example.test'], $copy->fresh()->data, 'dry run wrote nothing');

        $this->artisan('forms:repair-answer-keys', ['--apply' => true])->assertSuccessful();
        $this->assertEquals([$now['name'] => 'Thandi', $now['email'] => 't@example.test'], $copy->fresh()->data);
    }

    public function test_a_removed_field_keeps_its_old_key_and_ambiguous_copies_are_left_alone(): void
    {
        Storage::fake('local');
        $form = $this->form();

        $this->travel(-3)->days();
        $v1 = $this->oldSave($form, [['text', 'A', 'a'], ['text', 'B', 'b'], ['text', 'C', 'c']]);
        $this->travel(1)->days();
        // Only B answered: B alone fits three offsets (A, B or C) -- ambiguous.
        $ambiguous = FormSubmission::query()->create(['form_id' => $form->id, 'submitted_at' => now(), 'data' => [$v1['b'] => 'only b']]);
        // A and C answered: only one offset fits.
        $clear = FormSubmission::query()->create(['form_id' => $form->id, 'submitted_at' => now(), 'data' => [$v1['a'] => 'a', $v1['c'] => 'c']]);
        $this->travel(1)->days();
        $now = $this->oldSave($form, [['text', 'A', 'a'], ['text', 'B', 'b']]); // C removed
        $this->travelBack();

        $this->artisan('forms:repair-answer-keys', ['--apply' => true])->assertSuccessful();

        $this->assertSame([$v1['b'] => 'only b'], $ambiguous->fresh()->data);
        $this->assertEquals([$now['a'] => 'a', $v1['c'] => 'c'], $clear->fresh()->data);
    }
}
