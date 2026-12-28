<?php

/*
 * For the MariaDB rehearsal: six processes do the same thing at the same moment. One approver's six clicks decide one step, two approvers of one
 * step give one decision, six tabs of the builder keep one save, and one answer sent six times is kept once. SQLite has one writer at a time, so
 * the test suite cannot show this. It commits rows: never for a real database.
 *
 *   php tests/Fixtures/together-race.php                               (starts the processes and counts)
 *   php tests/Fixtures/together-race.php <what> <id> <user,n> <start>  (one of them)
 */

use App\Livewire\Forms\Builder;
use App\Livewire\Forms\PublicView;
use App\Models\Form;
use App\Models\FormApprovalStep;
use App\Models\FormSubmission;
use App\Models\SubmissionApproval;
use App\Models\User;
use App\Services\ApprovalChainRunner;
use App\Support\FieldTypes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['queue.default' => 'null', 'mail.default' => 'array', 'cache.default' => 'array', 'session.driver' => 'array', 'dotforms.forms.min_submit_seconds' => 0]);

if (isset($argv[1])) {
    [$who, $n] = array_map('intval', explode(',', $argv[3]));
    $go = match ($argv[1]) {
        'decide' => function () use ($argv, $who, $n): Closure {
            $copy = FormSubmission::query()->findOrFail((int) $argv[2]);
            $form = Form::withoutTeamScope()->findOrFail($copy->form_id);
            $user = User::query()->findOrFail($who);

            return function () use ($form, $copy, $user, $n): string {
                try {
                    app(ApprovalChainRunner::class)->decide($form, $copy, $user, $n % 2 === 0 ? 'approved' : 'rejected', 'Race reason');

                    return 'decided';
                } catch (AuthorizationException) {
                    return 'refused';
                }
            };
        },
        'save' => function () use ($argv, $who, $n): Closure {
            $form = Form::withoutTeamScope()->findOrFail((int) $argv[2]);
            $user = User::query()->findOrFail($who);
            $tab = Livewire::actingAs($user)->test(Builder::class, ['team' => $user->currentTeam, 'form' => $form])->set('title', 'Tab '.$n);

            return function () use ($tab): string {
                $tab->call('saveDraft')->assertHasNoErrors();

                return (int) $tab->get('loadedRevision') === 1 ? 'saved' : 'refused';
            };
        },
        'send' => function () use ($argv): Closure {
            $form = Form::withoutTeamScope()->findOrFail((int) $argv[2]);
            // The page makes its token when it opens, and nobody can set it from outside: a page sent twice has the same one.
            Str::createUuidsUsing(fn () => Uuid::fromString('11111111-1111-4111-8111-'.str_pad((string) $form->id, 12, '0', STR_PAD_LEFT)));
            $page = Livewire::test(PublicView::class, ['slug' => $form->slug]);
            Str::createUuidsNormally();
            $page->set('answers.'.$form->fields()->firstOrFail()->id, 'the same answer');

            return fn (): string => $page->call('submit')->errors()->isEmpty() ? 'receipt' : 'error '.$page->errors()->first();
        },
    };
    $run = $go();
    while (microtime(true) < (float) $argv[4]) {
        usleep(200);
    }
    echo $run();
    exit(0);
}

/**
 * @param  list<int>  $users
 * @return array<string, int> what the six said
 */
function six(string $what, int $id, array $users): array
{
    $start = sprintf('%.4F', microtime(true) + 3.5);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $id, $users[$n % count($users)].','.$n, $start]), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.mb_substr($p->getOutput().$p->getErrorOutput(), 0, 400), $all));
    ksort($said);

    return $said;
}

$bad = 0;
$say = function (string $what, int $round, bool $ok, array $said) use (&$bad): void {
    $bad += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ')."round {$round}, {$what}: ".json_encode($said)."\n";
};

for ($round = 1; $round <= 3; $round++) {
    $owner = User::factory()->withPersonalTeam()->create();
    $team = $owner->ownedTeams()->firstOrFail();
    $owner->forceFill(['current_team_id' => $team->id])->save();
    $approvers = array_map(function () use ($team): int {
        $user = User::factory()->create();
        $team->users()->attach($user, ['role' => 'editor']);
        $user->forceFill(['current_team_id' => $team->id])->save();

        return (int) $user->id;
    }, range(1, 3));
    $form = Form::query()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'title' => 'Race', 'slug' => 'together-'.uniqid(), 'settings' => [], 'is_published' => true]);
    $form->fields()->create(['type' => 'text', 'label' => 'Item', 'options' => ['field_key' => 'item'], 'validation_rules' => FieldTypes::storedRules('text'), 'order' => 1]);
    FormApprovalStep::factory()->create(['form_id' => $form->id, 'position' => 1, 'label' => 'First', 'approver_ids' => [$approvers[0]]]);
    FormApprovalStep::factory()->create(['form_id' => $form->id, 'position' => 2, 'label' => 'Second', 'approver_ids' => [$approvers[1], $approvers[2]]]);

    $said = six('send', $form->id, [$owner->id]);
    $copies = FormSubmission::query()->where('form_id', $form->id)->get();
    $say('one answer sent six times', $round, $said === ['receipt' => 6] && $copies->count() === 1 && SubmissionApproval::query()->where('form_submission_id', $copies->first()?->id)->count() === 2, $said);

    $copy = FormSubmission::query()->create(['form_id' => $form->id, 'data' => ['1' => 'Laptop'], 'submitted_at' => now(), 'status' => 'new']);
    app(ApprovalChainRunner::class)->start($copy);
    SubmissionApproval::query()->where('form_submission_id', $copy->id)->where('position', 1)->update(['decision' => 'approved', 'decided_by' => $approvers[0], 'decided_at' => now()]);
    $said = six('decide', $copy->id, [$approvers[1], $approvers[2]]);
    $last = SubmissionApproval::query()->where('form_submission_id', $copy->id)->where('position', 2)->firstOrFail();
    $say('two approvers of the last step', $round, $said === ['decided' => 1, 'refused' => 5] && $last->decision !== null && $copy->fresh()?->decision === $last->decision, $said);

    $copy = FormSubmission::query()->create(['form_id' => $form->id, 'data' => ['1' => 'Desk'], 'submitted_at' => now(), 'status' => 'new']);
    app(ApprovalChainRunner::class)->start($copy);
    $said = six('decide', $copy->id, [$approvers[0]]);
    $decided = SubmissionApproval::query()->where('form_submission_id', $copy->id)->whereNotNull('decision')->pluck('position')->all();
    $say('one approver clicks six times', $round, $said === ['decided' => 1, 'refused' => 5] && $decided === [1], $said);

    $said = six('save', $form->id, [$owner->id]);
    $fresh = $form->fresh();
    $say('six tabs save one form', $round, $said === ['refused' => 5, 'saved' => 1] && (int) $fresh?->builder_revision === 1 && $form->fields()->count() === 1, $said);
}
exit($bad === 0 ? 0 : 1);
