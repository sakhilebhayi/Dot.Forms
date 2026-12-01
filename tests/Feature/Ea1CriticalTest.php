<?php

namespace Tests\Feature;

use App\Exports\FormSubmissionsExport;
use App\Livewire\Forms\Builder;
use App\Livewire\Forms\Submissions;
use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\FormUserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-1: the two Critical findings (S-01 cross-tenant read, F-01 answers detached by
 * every builder save) and the High authorisation findings S-03, S-04 and S-05.
 */
class Ea1CriticalTest extends TestCase
{
    use RefreshDatabase;

    private function form(User $owner, array $fields = ['Full name']): Form
    {
        $form = Form::query()->create([
            'team_id' => $owner->currentTeam->id,
            'user_id' => $owner->id,
            'title' => 'Intake',
            'slug' => 'intake-'.uniqid(),
            'settings' => [],
            'is_published' => true,
        ]);

        foreach ($fields as $i => $label) {
            $form->fields()->create([
                'type' => 'text',
                'label' => $label,
                'options' => ['field_key' => 'key-'.$i],
                'validation_rules' => [],
                'order' => $i + 1,
            ]);
        }

        return $form->fresh('fields');
    }

    private function member(User $owner, string $role): User
    {
        $user = User::factory()->create();
        $owner->currentTeam->users()->attach($user, ['role' => $role]);
        $user->forceFill(['current_team_id' => $owner->currentTeam->id])->save();

        return $user;
    }

    // S-01 ---------------------------------------------------------------------------

    public function test_the_desk_exposes_no_method_that_reads_another_companys_copy(): void
    {
        $victim = User::factory()->withPersonalTeam()->create();
        $victimForm = $this->form($victim);
        $secret = FormSubmission::query()->create([
            'form_id' => $victimForm->id,
            'data' => [$victimForm->fields->first()->id => 'VICTIM-SECRET'],
            'submitted_at' => now(),
        ]);

        $attacker = User::factory()->withPersonalTeam()->create();
        $attackerForm = $this->form($attacker);
        $this->actingAs($attacker);

        $desk = Livewire::test(Submissions::class, ['team' => $attacker->currentTeam, 'form' => $attackerForm]);

        foreach (['fieldValue', 'collectableFields', 'activeSubmissionRows', 'assignees'] as $method) {
            try {
                $desk->call($method, $secret->id, $victimForm->fields->first()->id);
                $returned = json_encode($desk->effects['returns'] ?? null);
            } catch (\Throwable) {
                $returned = '';
            }

            $this->assertStringNotContainsString('VICTIM-SECRET', $returned, $method.' leaked another company\'s answer');
        }

        // Opening a foreign copy by id is a 404, never a read.
        $this->expectException(ModelNotFoundException::class);
        $desk->call('viewSubmission', $secret->id);
    }

    // F-01 ---------------------------------------------------------------------------

    public function test_answers_stay_attached_after_saves_autosaves_reorders_and_reverts(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner, ['Full name', 'Company']);
        [$name, $company] = $form->fields->values()->all();

        FormSubmission::query()->create([
            'form_id' => $form->id,
            'data' => [$name->id => 'Thandi', $company->id => 'Acme'],
            'submitted_at' => now(),
        ]);

        $this->actingAs($owner);
        $builder = Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form]);

        // An edit, a save, a reorder, an added field, another save.
        $builder->set('fields.0.label', 'Your full name')->call('saveDraft')->assertHasNoErrors();
        $builder->call('moveFieldDown', 0)->call('addField', 'email')->call('saveDraft')->assertHasNoErrors();

        $ids = $form->fresh()->fields()->pluck('id')->all();
        $this->assertContains($name->id, $ids, 'the edited field kept its id');
        $this->assertContains($company->id, $ids, 'the moved field kept its id');

        // Revert to the very first snapshot: still the same ids.
        $first = $form->versions()->orderBy('version_number')->first();
        $builder->call('revertToVersion', $first->id);
        $this->assertSame([$name->id, $company->id], $form->fresh()->fields()->orderBy('order')->pluck('id')->all());

        // The desk and the export still show the answers.
        Livewire::test(Submissions::class, ['team' => $owner->currentTeam, 'form' => $form->fresh()])
            ->assertSee('Thandi')
            ->assertSee('Acme');

        $rows = (new FormSubmissionsExport($form->fresh('fields'), [$name->id, $company->id]))->array();
        $this->assertStringContainsString('Thandi', json_encode($rows));
    }

    public function test_removing_a_field_deletes_only_that_field(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner, ['A', 'B', 'C']);
        [$a, $b, $c] = $form->fields->values()->all();

        $this->actingAs($owner);
        Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->call('removeField', 1)
            ->call('saveDraft')
            ->assertHasNoErrors();

        $this->assertSame([$a->id, $c->id], $form->fresh()->fields()->orderBy('order')->pluck('id')->all());
    }

    public function test_a_field_saved_before_builder_keys_existed_keeps_its_id(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner, []);
        $legacy = $form->fields()->create([
            'type' => 'text', 'label' => 'Old', 'options' => [], 'validation_rules' => [], 'order' => 1,
        ]);

        $this->actingAs($owner);
        Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form->fresh()])
            ->call('saveDraft')
            ->call('saveDraft');

        $this->assertSame([$legacy->id], $form->fresh()->fields()->pluck('id')->all());
        $this->assertNotEmpty($legacy->fresh()->options['field_key'] ?? null, 'the legacy field now carries a key');
    }

    public function test_autosave_writes_nothing_when_nothing_changed(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);

        $this->actingAs($owner);
        $builder = Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form]);

        $builder->call('autoSave')->call('autoSave')->call('autoSave');
        $this->assertSame(0, $form->versions()->count());

        $builder->set('title', 'Intake (revised)')->call('autoSave');
        $this->assertSame(1, $form->versions()->count());

        $builder->call('autoSave');
        $this->assertSame(1, $form->versions()->count());
    }

    // S-03 ---------------------------------------------------------------------------

    public function test_an_editor_cannot_grant_form_roles(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $editor = $this->member($owner, 'editor');

        $this->actingAs($editor);
        Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->set('selectedMemberId', $editor->id)
            ->set('selectedMemberRole', 'owner')
            ->call('assignMemberRole')
            ->assertForbidden();

        $this->assertFalse($form->fresh()->isApprover($editor));
    }

    public function test_roles_go_only_to_members_and_owner_only_from_the_owner_or_creator(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $formOwner = $this->member($owner, 'viewer');
        $colleague = $this->member($owner, 'viewer');
        $outsider = User::factory()->withPersonalTeam()->create();
        FormUserRole::create(['form_id' => $form->id, 'user_id' => $formOwner->id, 'role' => 'owner']);

        // The team owner cannot give a role to someone outside the company.
        $this->actingAs($owner);
        Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->set('selectedMemberId', $outsider->id)
            ->set('selectedMemberRole', 'viewer')
            ->call('assignMemberRole')
            ->assertHasErrors('selectedMemberId');
        $this->assertDatabaseMissing('form_user_roles', ['user_id' => $outsider->id]);

        // A form owner (approver) can make a colleague an editor, but not an owner.
        $this->actingAs($formOwner);
        $builder = Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form]);
        $builder->set('selectedMemberId', $colleague->id)->set('selectedMemberRole', 'owner')
            ->call('assignMemberRole')->assertHasErrors('selectedMemberRole');
        $builder->set('selectedMemberId', $colleague->id)->set('selectedMemberRole', 'editor')
            ->call('assignMemberRole')->assertHasNoErrors();
        $this->assertDatabaseHas('form_user_roles', ['user_id' => $colleague->id, 'role' => 'editor']);

        // Nobody changes their own role.
        $builder->set('selectedMemberId', $formOwner->id)->set('selectedMemberRole', 'viewer')
            ->call('assignMemberRole')->assertHasErrors('selectedMemberId');
    }

    // S-04 ---------------------------------------------------------------------------

    public function test_a_viewer_reads_copies_but_cannot_change_or_delete_them(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $copy = FormSubmission::query()->create([
            'form_id' => $form->id, 'data' => [$form->fields->first()->id => 'Kept'], 'submitted_at' => now(),
        ]);
        $viewer = $this->member($owner, 'viewer');

        $this->actingAs($viewer);
        $desk = Livewire::test(Submissions::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->assertOk()
            ->assertSee('Kept')
            ->assertDontSee('Delete Selected');

        foreach ([
            ['setStatus', [$copy->id, 'done']],
            ['decide', [$copy->id, 'approved']],
            ['assign', [$copy->id, $viewer->id]],
        ] as [$method, $args]) {
            Livewire::test(Submissions::class, ['team' => $owner->currentTeam, 'form' => $form])
                ->call($method, ...$args)
                ->assertForbidden();
        }

        $desk->set('selectedSubmissionIds', [$copy->id])->call('deleteSelected')->assertForbidden();

        $this->assertDatabaseHas('form_submissions', ['id' => $copy->id, 'decision' => null, 'assigned_to' => null]);
    }

    public function test_an_editor_can_work_copies(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $copy = FormSubmission::query()->create(['form_id' => $form->id, 'data' => [], 'submitted_at' => now()]);
        $editor = $this->member($owner, 'editor');

        $this->actingAs($editor);
        Livewire::test(Submissions::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->call('decide', $copy->id, 'approved')
            ->assertOk();

        $this->assertSame('approved', $copy->fresh()->decision);
    }

    // S-05 ---------------------------------------------------------------------------

    public function test_a_member_removed_from_the_company_loses_an_open_desk_and_builder(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        FormSubmission::query()->create(['form_id' => $form->id, 'data' => [], 'submitted_at' => now()]);
        $editor = $this->member($owner, 'editor');

        $this->actingAs($editor);
        $desk = Livewire::test(Submissions::class, ['team' => $owner->currentTeam, 'form' => $form])->assertOk();
        $builder = Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form])->assertOk();

        $owner->currentTeam->users()->detach($editor);
        $editor->forceFill(['current_team_id' => null])->save();
        $this->actingAs($editor->fresh());

        $desk->call('exportCsv')->assertForbidden();
        $builder->call('saveDraft')->assertForbidden();
    }
}
