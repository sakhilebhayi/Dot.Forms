<?php

/*
 | EA-6 (P-05): measures the public form, the desk, the analytics page, an export and
 | submits (one at a time and concurrently) against a real SQLite file in the production
 | configuration (WAL, busy_timeout, IMMEDIATE transactions; cache, queue and sessions in
 | the same file). Reads the app through its public routes and components only, so the
 | same script runs on the code before and after EA-6.
 |
 |   php bin/ea6-measure.php run [--copies=10000] [--workers=8] [--submits=15] [--label=after]
 |
 | Prints one JSON document. Uses a throw-away database under the system temp directory.
 */

use App\Exports\FormSubmissionsExport;
use App\Jobs\BuildSubmissionsExportJob;
use App\Livewire\Forms\PublicView;
use App\Models\Form;
use App\Models\FormExport;
use App\Models\User;
use App\Support\AnswerSearch;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
$args = $argv;
array_shift($args);
$mode = array_shift($args) ?? 'run';
$opts = [];
$positional = [];
foreach ($args as $arg) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    } else {
        $positional[] = $arg;
    }
}

$db = $opts['db'] ?? (sys_get_temp_dir().'/ea6-measure-'.getmypid().'.sqlite');

foreach ([
    'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'DB_URL' => '',
    'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array',
    'BROADCAST_CONNECTION' => 'null', 'DOTFORMS_MIN_SUBMIT_SECONDS' => '0', 'DOTFORMS_MAX_COPIES_PER_HOUR' => '0',
    'LOG_CHANNEL' => 'stderr', 'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', 'FILESYSTEM_DISK' => 'local',
] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require $root.'/vendor/autoload.php';

function boot(string $root)
{
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    return $app;
}

function pct(array $values, float $p): float
{
    sort($values);
    if ($values === []) {
        return 0.0;
    }

    return round($values[(int) min(count($values) - 1, floor(count($values) * $p))], 2);
}

function stats(array $ms): array
{
    return ['n' => count($ms), 'p50_ms' => pct($ms, 0.5), 'p95_ms' => pct($ms, 0.95), 'max_ms' => round(max($ms ?: [0]), 2)];
}

function child(string $root, string $db, string $scenario, array $extra = []): array
{
    $cmd = [PHP_BINARY, '-d', 'memory_limit=2G', $root.'/bin/ea6-measure.php', 'scenario', $scenario, '--db='.$db];
    foreach ($extra as $k => $v) {
        $cmd[] = "--$k=$v";
    }
    $out = shell_exec(implode(' ', array_map('escapeshellarg', $cmd)).' 2>&1');
    $line = collect(explode("\n", (string) $out))->reverse()->first(fn ($l) => str_starts_with(trim($l), '{'));

    return $line ? json_decode($line, true) : ['error' => substr((string) $out, -600)];
}

/* ---------------------------------------------------------------- orchestrator */
if ($mode === 'run') {
    @unlink($db);
    @unlink($db.'-wal');
    @unlink($db.'-shm');
    touch($db);
    $result = ['label' => $opts['label'] ?? 'run', 'php' => PHP_VERSION, 'copies' => (int) ($opts['copies'] ?? 10000)];
    $result['seed'] = child($root, $db, 'seed', ['copies' => $result['copies']]);
    foreach (['load', 'desk', 'desk-search', 'analytics', 'submit-single', 'export-csv', 'export-xlsx'] as $s) {
        $result[$s] = child($root, $db, $s);
    }

    $workers = (int) ($opts['workers'] ?? 8);
    $submits = (int) ($opts['submits'] ?? 15);
    $result['concurrent_submit'] = concurrent($root, $db, $workers, $submits, false);
    $result['concurrent_submit_during_export'] = concurrent($root, $db, $workers, $submits, true);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    @unlink($db);
    @unlink($db.'-wal');
    @unlink($db.'-shm');
    exit(0);
}

function concurrent(string $root, string $db, int $workers, int $submits, bool $withExport): array
{
    $gate = $db.'.go';
    @unlink($gate);
    $procs = [];
    $files = [];
    for ($i = 0; $i < $workers; $i++) {
        $files[$i] = $db.".w$i.json";
        @unlink($files[$i]);
        $cmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'memory_limit=1G', $root.'/bin/ea6-measure.php', 'scenario', 'submit-worker', '--db='.$db, '--submits='.$submits, '--gate='.$gate])).' > '.escapeshellarg($files[$i]).' 2>&1';
        $procs[] = proc_open($cmd, [], $pipes);
    }
    $exportProc = null;
    $exportFile = $db.'.export.json';
    if ($withExport) {
        $cmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'memory_limit=2G', $root.'/bin/ea6-measure.php', 'scenario', 'export-csv', '--db='.$db, '--gate='.$gate])).' > '.escapeshellarg($exportFile).' 2>&1';
        $exportProc = proc_open($cmd, [], $p2);
    }
    sleep(4); // let every process boot, then release them together
    $t0 = microtime(true);
    touch($gate);
    foreach ($procs as $p) {
        proc_close($p);
    }
    $wall = microtime(true) - $t0;
    if ($exportProc) {
        proc_close($exportProc);
    }
    $all = [];
    $failed = 0;
    $errors = [];
    foreach ($files as $f) {
        $line = collect(explode("\n", (string) @file_get_contents($f)))->reverse()->first(fn ($l) => str_starts_with(trim($l), '{'));
        $r = $line ? json_decode($line, true) : null;
        if (! $r) {
            $failed += 1;
            $errors[] = substr((string) @file_get_contents($f), -300);

            continue;
        }
        $all = array_merge($all, $r['ms']);
        $failed += $r['failed'];
        $errors = array_merge($errors, $r['errors']);
        @unlink($f);
    }
    $out = stats($all) + ['workers' => $workers, 'submits_attempted' => $workers * $submits, 'submits_ok' => count($all), 'failed' => $failed, 'wall_s' => round($wall, 2), 'throughput_per_s' => round(count($all) / max($wall, 0.001), 1), 'errors' => array_values(array_unique(array_slice($errors, 0, 3)))];
    if ($withExport) {
        $line = collect(explode("\n", (string) @file_get_contents($exportFile)))->reverse()->first(fn ($l) => str_starts_with(trim($l), '{'));
        $out['export'] = $line ? json_decode($line, true) : ['error' => substr((string) @file_get_contents($exportFile), -300)];
        @unlink($exportFile);
    }
    @unlink($gate);

    return $out;
}

/* ---------------------------------------------------------------- scenarios */
$scenario = $positional[0] ?? '';
$app = boot($root);

function emit(array $data): never
{
    echo json_encode($data, JSON_UNESCAPED_SLASHES)."\n";
    exit(0);
}

function request_ms($app, User $user, string $uri, int $reps, bool $auth = true): array
{
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $ms = [];
    $queries = 0;
    $status = 0;
    $n = 0;
    DB::listen(function () use (&$n): void {
        $n++;
    });
    $body = '';
    for ($i = 0; $i < $reps + 2; $i++) {
        if ($auth) {
            Auth::guard('web')->setUser($user);
        }
        $n = 0;
        $t = microtime(true);
        $response = $kernel->handle(Request::create($uri, 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.1']));
        $elapsed = (microtime(true) - $t) * 1000;
        $status = $response->getStatusCode();
        $body = $status >= 400 ? substr(strip_tags((string) $response->getContent()), 0, 300) : '';
        if ($i >= 2) { // two warm-ups
            $ms[] = $elapsed;
            $queries = $n;
        }
    }

    return stats($ms) + ['status' => $status, 'queries' => $queries] + ($body !== '' ? ['body' => $body] : []);
}

function owner(): User
{
    return User::query()->orderBy('id')->firstOrFail();
}

function bigForm(): Form
{
    return Form::withoutTeamScope()->where('slug', 'big-intake')->firstOrFail();
}

switch ($scenario) {
    case 'seed':
        Artisan::call('migrate', ['--force' => true]);
        $copies = (int) ($opts['copies'] ?? 10000);
        $user = User::factory()->withPersonalTeam()->create(['email' => 'perf@example.test']);
        $team = $user->currentTeam;
        $hasText = Schema::hasColumn('form_submissions', 'search_text');
        $words = ['Thandi', 'Sipho', 'Naledi', 'Zoë Müller', 'Acme / Cape Town', 'leave request', 'invoice 100%', 'Pretoria', 'Durban', 'support'];
        $make = function (string $title, string $slug, int $n) use ($user, $team, $words, $hasText) {
            $form = Form::query()->create(['team_id' => $team->id, 'user_id' => $user->id, 'title' => $title, 'slug' => $slug, 'settings' => [], 'is_published' => true, 'views_count' => 50]);
            $ids = [];
            foreach (['Name', 'Company', 'Message'] as $i => $label) {
                $ids[] = $form->fields()->create(['type' => 'text', 'label' => $label, 'options' => ['field_key' => 'f'.$i], 'validation_rules' => [], 'order' => $i + 1])->id;
            }
            $rows = [];
            for ($i = 0; $i < $n; $i++) {
                $data = [$ids[0] => $words[$i % 10].' '.$i, $ids[1] => $words[($i + 3) % 10], $ids[2] => 'Message number '.$i.' about '.$words[($i + 5) % 10]];
                $row = [
                    'form_id' => $form->id, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'submitted_at' => now()->subMinutes($i)->toDateTimeString(),
                    'completion_seconds' => 20 + $i % 60, 'created_at' => now(), 'updated_at' => now(), 'status' => 'new',
                ];
                if ($hasText) {
                    $row['search_text'] = class_exists(AnswerSearch::class) && method_exists(AnswerSearch::class, 'textFor') ? AnswerSearch::textFor($data) : null;
                }
                $rows[] = $row;
                if (count($rows) === 500) {
                    DB::table('form_submissions')->insert($rows);
                    $rows = [];
                }
            }
            if ($rows) {
                DB::table('form_submissions')->insert($rows);
            }

            return $form;
        };
        $make('Big intake', 'big-intake', $copies);
        for ($i = 1; $i <= 20; $i++) {
            $make("Form $i", "form-$i", 6);
        }
        emit(['copies' => $copies, 'forms' => 21, 'db_mb' => (function () use ($db) {
            clearstatcache();
            DB::statement('PRAGMA wal_checkpoint(TRUNCATE)');
            clearstatcache();

            return round(filesize($db) / 1048576, 1);
        })()]);

    case 'load':
        emit(request_ms($app, owner(), '/forms/big-intake', 40, false));

    case 'desk':
        $f = bigForm();
        emit(request_ms($app, owner(), "/teams/{$f->team_id}/forms/{$f->id}/submissions", 15));

    case 'desk-search':
        $f = bigForm();
        emit(request_ms($app, owner(), "/teams/{$f->team_id}/forms/{$f->id}/submissions?q=".urlencode('müller'), 15));

    case 'analytics':
        emit(request_ms($app, owner(), '/dashboard/analytics', 10));

    case 'submit-single':
    case 'submit-worker':
        $f = bigForm();
        $fid = $f->fields()->orderBy('order')->value('id');
        if (isset($opts['gate'])) {
            while (! file_exists($opts['gate'])) {
                usleep(2000);
            }
        }
        $n = (int) ($opts['submits'] ?? 30);
        $ms = [];
        $failed = 0;
        $errors = [];
        for ($i = 0; $i < $n; $i++) {
            RateLimiter::clear('form-submit:'.$f->id.':127.0.0.1');
            RateLimiter::clear('form-attempt:'.$f->id.':127.0.0.1');
            $t = microtime(true);
            try {
                $c = Livewire\Livewire::test(PublicView::class, ['slug' => $f->slug])
                    ->set('answers.'.$fid, 'Perf '.Str::random(8).' '.getmypid())
                    ->call('submit');
                $ok = ! $c->errors()->isNotEmpty() && $c->get('submitted') === true;
                if ($ok) {
                    $ms[] = (microtime(true) - $t) * 1000;
                } else {
                    $failed++;
                    $errors[] = json_encode($c->errors()->toArray());
                }
            } catch (Throwable $e) {
                $failed++;
                $errors[] = substr($e->getMessage(), 0, 160);
            }
        }
        emit(['ms' => $ms, 'failed' => $failed, 'errors' => $errors] + ($scenario === 'submit-single' ? stats($ms) : []));

    case 'export-csv':
    case 'export-xlsx':
        $f = bigForm()->load('fields');
        $ids = $f->fields->pluck('id')->all();
        $format = $scenario === 'export-csv' ? 'csv' : 'xlsx';
        if (isset($opts['gate'])) {
            while (! file_exists($opts['gate'])) {
                usleep(2000);
            }
        }
        $t = microtime(true);
        if (class_exists(BuildSubmissionsExportJob::class)) {
            $e = FormExport::query()->create(['team_id' => $f->team_id, 'form_id' => $f->id, 'user_id' => owner()->id, 'format' => $format, 'field_ids' => $ids, 'status' => 'pending']);
            $t1 = microtime(true);
            $enqueueMs = round((microtime(true) - $t) * 1000, 1);
            (new BuildSubmissionsExportJob($e->id))->handle();
            $bytes = Storage::disk('local')->size($e->fresh()->path);
            emit(['mode' => 'queued job', 'request_ms' => $enqueueMs, 'build_s' => round(microtime(true) - $t1, 2), 'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'rows' => $e->fresh()->row_count, 'bytes' => $bytes]);
        }
        $export = new FormSubmissionsExport($f, $ids);
        $raw = Maatwebsite\Excel\Facades\Excel::raw($export, $format === 'csv' ? Excel::CSV : Excel::XLSX);
        emit(['mode' => 'in the request', 'request_ms' => round((microtime(true) - $t) * 1000, 1), 'build_s' => round(microtime(true) - $t, 2), 'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'rows' => $f->submissions()->count(), 'bytes' => strlen($raw)]);
}
emit(['error' => 'unknown scenario']);
