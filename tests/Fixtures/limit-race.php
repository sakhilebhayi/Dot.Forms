<?php

/*
 * For the MariaDB rehearsal: a form that takes three answers gets eight at the same moment, each from its own process, through the public page.
 * Exactly three may be kept. SQLite has one writer at a time, so the test suite cannot show this. It commits rows: never for a real database.
 *
 *   php tests/Fixtures/limit-race.php                    (starts the eight and counts)
 *   php tests/Fixtures/limit-race.php <slug> <n> <start> (one of them)
 */

use App\Livewire\Forms\PublicView;
use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['queue.default' => 'null', 'mail.default' => 'array', 'cache.default' => 'array', 'session.driver' => 'array', 'dotforms.forms.min_submit_seconds' => 0]);

if (isset($argv[1])) {
    $page = Livewire::test(PublicView::class, ['slug' => $argv[1]]);
    $field = Form::withoutTeamScope()->where('slug', $argv[1])->firstOrFail()->fields()->firstOrFail();
    $page->set('answers.'.$field->id, 'answer '.$argv[2]);
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    $errors = $page->call('submit')->errors();
    echo $errors->isEmpty() ? 'kept' : 'refused: '.$errors->first();
    exit(0);
}

const ALLOWED = 3;
$bad = 0;
for ($round = 1; $round <= 5; $round++) {
    $owner = User::factory()->withPersonalTeam()->create();
    $form = Form::query()->create([
        'team_id' => $owner->ownedTeams()->firstOrFail()->id, 'user_id' => $owner->id, 'title' => 'Race', 'slug' => 'race-'.uniqid(), 'settings' => ['limit_responses' => ALLOWED], 'is_published' => true,
    ]);
    $form->fields()->create(['type' => 'text', 'label' => 'Answer', 'options' => ['field_key' => 'a'], 'validation_rules' => [], 'order' => 1]);

    $start = microtime(true) + 3.5;
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $form->slug, (string) $n, sprintf('%.4F', $start)]), range(1, 8));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.mb_substr($p->getOutput().$p->getErrorOutput(), 0, 300), $all));
    $kept = FormSubmission::query()->where('form_id', $form->id)->count();
    $ok = $kept === ALLOWED && ($said['kept'] ?? 0) === ALLOWED && ($said['refused: This form has received all the answers it takes.'] ?? 0) === 8 - ALLOWED;
    $bad += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ')."round {$round}: {$kept} of 8 kept, ".ALLOWED.' allowed; '.json_encode($said)."\n";
}
exit($bad === 0 ? 0 : 1);
