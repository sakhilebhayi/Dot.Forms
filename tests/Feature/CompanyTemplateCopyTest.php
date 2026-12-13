<?php

namespace Tests\Feature;

use App\Livewire\Forms\Templates;
use App\Models\Form;
use App\Models\FormTemplate;
use App\Models\User;
use App\Support\FormTemplates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Connected template library T5, the business level: an official template copied into the company's own templates,
 * where it can be renamed and described. The official one never changes; the copy says where it came from.
 */
class CompanyTemplateCopyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($this->owner);
    }

    public function test_making_it_ours_copies_the_official_template_once_and_says_where_it_came_from(): void
    {
        $team = $this->owner->currentTeam;
        $official = FormTemplates::find('leave-application');

        $this->get(route('teams.forms.templates.library', [$team, 'leave-application']))->assertSee('Make it ours');
        $this->followingRedirects()->post(route('teams.forms.templates.library.copy', [$team, 'leave-application']))
            ->assertSee('&quot;Leave application&quot; is now one of '.e($team->name).'&#039;s templates.', false);
        $this->followingRedirects()->post(route('teams.forms.templates.library.copy', [$team, 'leave-application']))
            ->assertSee('is already one of');

        $copy = FormTemplate::query()->sole();
        $this->assertSame($team->id, $copy->team_id);
        $this->assertSame(['slug' => 'leave-application', 'name' => 'Leave application', 'version' => $official['standard']['version'],
            'jurisdiction' => 'ZA', 'notice' => $official['standard']['notice']], $copy->payload['based_on']);
        $this->assertSame($official['fields'], $copy->payload['fields']);
        $this->assertArrayNotHasKey('standard', $copy->payload);

        Livewire::test(Templates::class, ['team' => $team])
            ->assertSee('Based on the official Leave application, version '.$official['standard']['version']);
        Livewire::test(Templates::class, ['team' => $team])->assertSeeInOrder([$team->name."'s own templates", 'South Africa · A starting point, not legal advice.', 'Based on the official']);
        $this->get(route('teams.forms.templates.company', [$team, $copy]))->assertOk()->assertSee('Based on the official Leave application')
            ->assertSee('South Africa')->assertSee('A starting point, not legal advice.');

        // Using the copy makes the same form the official one makes.
        Livewire::test(Templates::class, ['team' => $team])->call('useTeamTemplate', $copy->id);
        $this->assertSame(count($official['fields']), Form::query()->sole()->fields()->count());
    }

    public function test_renaming_and_describing_the_copy_leaves_the_official_one_as_it_is(): void
    {
        $team = $this->owner->currentTeam;
        $before = FormTemplates::find('leave-application');

        $this->post(route('teams.forms.templates.library.copy', [$team, 'leave-application']))->assertRedirect(route('teams.forms.templates', $team));
        $copy = FormTemplate::query()->sole();

        Livewire::test(Templates::class, ['team' => $team])
            ->call('editTeamTemplate', $copy->id)->assertSet('editName', 'Leave application')
            ->set('editName', '')->call('saveTeamTemplate')->assertHasErrors('editName')
            ->set('editName', 'Mabena leave form')->set('editDescription', 'For the site teams.')->call('saveTeamTemplate')
            ->assertHasNoErrors()->assertSet('editingId', null)
            ->assertSee('Mabena leave form')->assertSee('For the site teams.');

        $this->assertSame('Mabena leave form', $copy->fresh()->name);

        // A draft from the renamed copy carries the new name.
        Livewire::test(Templates::class, ['team' => $team])->call('useTeamTemplate', $copy->id);
        $this->assertSame('Mabena leave form', Form::query()->sole()->title);
        $this->assertSame($before, FormTemplates::find('leave-application'));
    }

    public function test_a_viewer_cannot_copy_or_rename_and_another_company_cannot_touch_the_copy(): void
    {
        $team = $this->owner->currentTeam;
        $this->post(route('teams.forms.templates.library.copy', [$team, 'leave-application']));
        $copy = FormTemplate::query()->sole();

        $viewer = User::factory()->withPersonalTeam()->create();
        $team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);
        $this->post(route('teams.forms.templates.library.copy', [$team, 'job-application']))->assertForbidden();
        $this->get(route('teams.forms.templates.library', [$team, 'job-application']))->assertOk()->assertDontSee('Make it ours');
        Livewire::test(Templates::class, ['team' => $team])->assertDontSee('Rename')
            ->call('editTeamTemplate', $copy->id)->assertForbidden();

        $other = User::factory()->withPersonalTeam()->create();
        $this->actingAs($other);
        try {
            Livewire::test(Templates::class, ['team' => $other->currentTeam])->set('editingId', $copy->id)->set('editName', 'Taken')
                ->call('saveTeamTemplate');
            $this->fail('Another company renamed the copy.');
        } catch (ModelNotFoundException) {
            // the team-scoped findOrFail refused it
        }
        $this->assertSame('Leave application', $copy->fresh()->name);
        $this->post(route('teams.forms.templates.library.copy', [$team, 'leave-application']))->assertForbidden();
    }

    public function test_renaming_a_template_saved_from_the_press_keeps_the_forms_own_title(): void
    {
        $team = $this->owner->currentTeam;
        $template = FormTemplate::query()->create(['team_id' => $team->id, 'name' => 'Standard site visit', 'created_by' => $this->owner->id,
            'payload' => ['name' => 'Site visit form', 'fields' => [['key' => 'who', 'type' => 'text', 'label' => 'Visitor']]]]);

        Livewire::test(Templates::class, ['team' => $team])->call('editTeamTemplate', $template->id)
            ->set('editName', 'Site visit, short')->call('saveTeamTemplate')->call('useTeamTemplate', $template->id);

        $this->assertSame('Site visit form', $template->fresh()->payload['name']);
        $this->assertSame('Site visit form', Form::query()->sole()->title);
    }

    public function test_an_unknown_template_cannot_be_copied(): void
    {
        $team = $this->owner->currentTeam;
        $this->post(route('teams.forms.templates.library.copy', [$team, 'no-such-form']))->assertNotFound();
        $this->assertSame(0, FormTemplate::query()->count());
    }
}
