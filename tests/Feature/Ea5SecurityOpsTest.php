<?php

namespace Tests\Feature;

use App\Broadcasting\FormBuilderChannelAuthorizer;
use App\Models\Form;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** EA-5: security hardening and operations. */
class Ea5SecurityOpsTest extends TestCase
{
    use RefreshDatabase;

    /** Run $callback with environment variables set everywhere Laravel's env() looks (it reads $_ENV and $_SERVER before getenv). */
    private function withEnv(array $vars, callable $callback): mixed
    {
        $saved = [];

        foreach ($vars as $name => $value) {
            $saved[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        try {
            return $callback();
        } finally {
            foreach ($saved as $name => [$env, $envArr, $server]) {
                putenv($env === false ? $name : $name.'='.$env);
                $envArr === null ? $_ENV[$name] = null : $_ENV[$name] = $envArr;
                $server === null ? $_SERVER[$name] = null : $_SERVER[$name] = $server;
                if ($envArr === null) {
                    unset($_ENV[$name]);
                }
                if ($server === null) {
                    unset($_SERVER[$name]);
                }
            }
        }
    }

    private function workflow(string $name): string
    {
        $text = (string) file_get_contents(base_path('.github/workflows/'.$name));

        // The deploy's remote half lives in a file (GitHub refuses a run block with expressions over 21,000 characters);
        // the workflow streams it over ssh, so checks on "the deploy" read both.
        return $name === 'deploy.yml' ? $text."\n".(string) file_get_contents(base_path('scripts/deploy/remote-deploy.sh')) : $text;
    }

    public function test_no_workflow_run_block_with_expressions_exceeds_githubs_limit(): void
    {
        foreach (glob(base_path('.github/workflows/*.yml')) as $file) {
            $lines = explode("\n", (string) file_get_contents($file));
            for ($i = 0; $i < count($lines); $i++) {
                if (! preg_match('/^(\s*)run:\s*\|\s*$/', $lines[$i], $m)) {
                    continue;
                }
                $indent = strlen($m[1]);
                $block = [];
                for ($j = $i + 1; $j < count($lines) && (trim($lines[$j]) === '' || strlen($lines[$j]) - strlen(ltrim($lines[$j])) > $indent); $j++) {
                    $block[] = $lines[$j];
                }
                $text = implode("\n", $block);
                if (str_contains($text, '${{')) {
                    $this->assertLessThan(21000, strlen($text), basename($file).' line '.($i + 1).': a run block with ${{ }} over 21,000 characters stops the workflow from starting');
                }
                $i = $j - 1;
            }
        }
    }

    // ---- S-13: reset requests do not reveal which addresses have an account

    public function test_a_reset_request_for_an_unknown_address_looks_like_one_for_a_known_address(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $known = $this->from('/forgot-password')->post('/forgot-password', ['email' => $user->email]);
        $unknown = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody-'.Str::random(6).'@example.test']);

        $known->assertSessionHasNoErrors();
        $unknown->assertSessionHasNoErrors();
        $this->assertSame(session('status'), $known->getSession()->get('status'));
        $this->assertSame($known->getSession()->get('status'), $unknown->getSession()->get('status'));
        $this->assertNotEmpty($unknown->getSession()->get('status'));
        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
    }

    // ---- S-14: the InfoDot hand-off is throttled and its session is revocable

    public function test_the_ecosystem_sign_in_post_is_throttled(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->post('/auth/ecosystem', ['token' => 'nope'], ['Origin' => 'https://evil.example'])->assertStatus(303);
        }

        $this->post('/auth/ecosystem', ['token' => 'nope'], ['Origin' => 'https://evil.example'])->assertStatus(429);
    }

    private function handoffToken(User $user): string
    {
        $plain = Str::random(40);
        $row = [
            'tokenable_type' => User::class,
            'tokenable_id' => $user->getKey(),
            'name' => 'ecosystem-handoff',
            'token' => hash('sha256', $plain),
            'abilities' => json_encode(['ecosystem:read']),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('personal_access_tokens', 'expires_at')) {
            $row['expires_at'] = now()->addMinute();
        }

        return DB::table('personal_access_tokens')->insertGetId($row).'|'.$plain;
    }

    private function fromInfodot(): array
    {
        $infodot = parse_url((string) config('ecosystem.infodot.redeem_url', ''), PHP_URL_HOST);
        $host = is_string($infodot) && $infodot !== '' ? $infodot : (string) preg_replace('/^[^.]+\./', '', (string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return ['Origin' => 'https://'.$host];
    }

    public function test_a_hand_off_session_is_ended_by_a_back_channel_sign_out(): void
    {
        config(['dotsso.enabled' => true]);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->forceFill(['infodot_user_uuid' => 'uuid-ea5'])->save();

        $this->post('/auth/ecosystem', ['token' => $this->handoffToken($user)], $this->fromInfodot())->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('uuid-ea5', session('dotsso.session.sub'));
        $this->assertIsInt(session('dotsso.session.at_ms'));

        $this->get('/dashboard')->assertOk();

        // InfoDot says this person signed out, a moment after the session began.
        DB::table('dotsso_revocations')->insert([
            'sub' => 'uuid-ea5',
            'revoked_at_ms' => session('dotsso.session.at_ms') + 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->get('/dashboard')->assertRedirect(url('/'));
        $this->assertNull(session('dotsso.session'), 'the session was invalidated');
    }

    public function test_a_hand_off_for_someone_with_no_infodot_identity_records_nothing_to_revoke(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->post('/auth/ecosystem', ['token' => $this->handoffToken($user)], $this->fromInfodot())->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('dotsso.session'));
    }

    // ---- S-15: secure cookies in production, HSTS sub-domains only on request

    public function test_the_session_cookie_is_forced_secure_in_production_only(): void
    {
        $secure = fn (string $env) => $this->withEnv(['APP_ENV' => $env, 'SESSION_SECURE_COOKIE' => 'false'], fn () => (require config_path('session.php'))['secure']);

        $this->assertTrue($secure('production'), 'production forces HTTPS-only cookies even when the host .env says false');
        $this->assertNotTrue($secure('local'));
    }

    // ---- S-17: the builder presence channel refuses people who have left the company

    public function test_a_former_member_is_refused_on_the_builder_channel(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->currentTeam;
        $leaver = User::factory()->create();
        $team->users()->attach($leaver, ['role' => 'editor']);

        $form = Form::query()->create([
            'team_id' => $team->id, 'user_id' => $leaver->id, 'title' => 'Mine once', 'slug' => 'mine-once-'.Str::random(5),
            'settings' => [], 'is_published' => false,
        ]);

        $this->assertNotFalse(FormBuilderChannelAuthorizer::authorize($leaver, $form->id), 'a current member (and creator) is admitted');

        $team->users()->detach($leaver);

        $this->assertFalse(FormBuilderChannelAuthorizer::authorize($leaver->fresh(), $form->id), 'the creator who left the company is not');
    }

    // ---- O-06: config can be cached

    public function test_no_env_call_remains_outside_the_config_folder(): void
    {
        $offenders = [];

        foreach (['app', 'bootstrap', 'routes', 'database', 'resources/views'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! str_ends_with((string) $file, '.php') || str_contains((string) $file, '/bootstrap/cache/')) {
                    continue;
                }

                if (preg_match('/(?<![\w>:$])env\(/', (string) file_get_contents((string) $file))) {
                    $offenders[] = str_replace(base_path().'/', '', (string) $file);
                }
            }
        }

        $this->assertSame([], $offenders, 'env() returns null once the config is cached; read it in config/ and use config()');
    }

    public function test_trusted_proxies_are_read_from_config(): void
    {
        TrustProxies::flushState();
        config(['security.trusted_proxies' => '10.0.0.1, 10.0.0.2']);

        (new AppServiceProvider($this->app))->boot();

        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']);
        $middleware = new TrustProxies;
        $middleware->handle($request, fn () => response('ok'));

        $this->assertSame('203.0.113.9', $request->ip());

        TrustProxies::flushState();
    }

    // ---- O-04: production logging rotates

    public function test_in_production_the_log_rotates_and_debug_is_not_written(): void
    {
        $vars = ['LOG_STACK' => 'single', 'LOG_LEVEL' => 'debug'];

        $production = $this->withEnv($vars + ['APP_ENV' => 'production'], fn () => require config_path('logging.php'));
        $this->assertSame(['daily'], $production['channels']['stack']['channels']);
        $this->assertSame('info', $production['channels']['daily']['level']);

        $local = $this->withEnv($vars + ['APP_ENV' => 'local'], fn () => require config_path('logging.php'));
        $this->assertSame(['single'], $local['channels']['stack']['channels']);
        $this->assertSame('debug', $local['channels']['single']['level']);
    }

    // ---- O-08

    public function test_security_txt_is_served_and_the_policy_is_in_the_repository(): void
    {
        $response = $this->get('/.well-known/security.txt')->assertOk();

        $this->assertStringContainsString('Contact: mailto:', $response->getContent());
        $this->assertStringContainsString('Expires:', $response->getContent());
        $this->assertStringContainsString('Canonical: https://forms.infodot.co.za/.well-known/security.txt', $response->getContent());

        preg_match('/Expires: (\S+)/', $response->getContent(), $m);
        $this->assertTrue(Carbon::parse($m[1])->isFuture(), 'security.txt has expired: renew the Expires line');
        $this->assertFileExists(base_path('SECURITY.md'));
    }

    // ---- S-08 / O-02 / O-03 / O-05 / O-07: the workflows

    public function test_ci_gates_on_both_dependency_audits_and_dependabot_is_configured(): void
    {
        $ci = $this->workflow('ci.yml');

        $this->assertDoesNotMatchRegularExpression('/(composer-audit|npm-audit):(?:(?!\n  [a-z-]+:\n).)*continue-on-error: true/s', $ci, 'the audits gate');
        $this->assertStringContainsString('needs.composer-audit.result }}" = "success"', $ci);
        $this->assertStringContainsString('needs.npm-audit.result }}" = "success"', $ci);
        $this->assertFileExists(base_path('.github/dependabot.yml'));
    }

    public function test_every_workflow_declares_its_permissions(): void
    {
        foreach (glob(base_path('.github/workflows/*.yml')) as $file) {
            $this->assertMatchesRegularExpression('/^permissions:/m', (string) file_get_contents($file), basename($file).' needs a permissions: block');
        }
    }

    public function test_the_deploy_runs_only_from_main_and_installs_exactly_the_tested_commit(): void
    {
        $deploy = $this->workflow('deploy.yml');

        $this->assertStringContainsString('refs/heads/main', $deploy);
        $this->assertStringContainsString('DEPLOY_SHA="${{ github.sha }}"', $deploy);
        $this->assertStringContainsString('git reset --hard "$DEPLOY_SHA"', $deploy);
        $this->assertStringNotContainsString('reset --hard origin/main', $deploy, 'a deploy never installs whatever main has become since CI ran');
        $this->assertStringNotContainsString('-B main origin/main', $deploy);
        $this->assertStringContainsString('git merge-base --is-ancestor "$DEPLOY_SHA" origin/main', $deploy);
    }

    public function test_the_deploy_script_calls_no_new_artisan_command_the_host_release_might_lack(): void
    {
        $deploy = $this->workflow('deploy.yml');

        preg_match_all('/\$PHP artisan\s+([a-z:-]+)/', $deploy, $m);
        $allowed = ['down', 'up', 'migrate', 'migrate:status', 'config:clear', 'config:cache', 'route:clear', 'route:cache', 'view:clear', 'view:cache', 'event:clear', 'event:cache', 'schedule:run', 'queue:work'];

        $this->assertSame([], array_values(array_diff(array_unique($m[1]), $allowed)), 'only framework commands: a deploy runs the host\'s CURRENT release before the new code lands');
        $this->assertStringContainsString('config:cache || {', $deploy, 'a failed config cache must not leave the site down');
    }

    public function test_the_deploy_smoke_check_covers_the_scheduler_probe(): void
    {
        $this->assertStringContainsString('/up/scheduler', $this->workflow('deploy.yml'));
        $this->assertStringContainsString('storage/logs/laravel-*.log', $this->workflow('server-logs.yml'));
        $this->assertStringNotContainsString('ls -1t storage/logs/*.log', $this->workflow('server-logs.yml'));
    }

    public function test_the_guardian_token_never_travels_on_a_command_line(): void
    {
        $workflow = $this->workflow('set-guardian-token.yml');

        $this->assertDoesNotMatchRegularExpression('/GUARDIAN_TOKEN="\$\{\{ secrets\.GUARDIAN_TOKEN \}\}"/', $workflow);
        $this->assertStringNotContainsString('mv .env.guardian-tmp .env', $workflow, 'mv would replace .env with a file of different owner and mode');
        $this->assertStringContainsString('umask 077', $workflow);
    }

    /** The backup block in deploy.yml, extracted and run for real against a throwaway database. */
    private function runDeployBackup(string $app, string $dir): Process
    {
        $deploy = $this->workflow('deploy.yml');
        $this->assertSame(1, preg_match("/<<'PHPBACKUP'\n(.*?)\n\s*PHPBACKUP\n/s", $deploy, $m));
        $script = implode("\n", array_map(fn ($l) => preg_replace('/^ {10}/', '', $l), explode("\n", $m[1])));

        $process = new Process([PHP_BINARY, '-r', '?>'.$script], null, ['DEPLOY_PATH' => $app, 'BACKUP_DIR' => $dir, 'STAMP' => '20261202T000000Z']);
        $process->run();

        return $process;
    }

    public function test_the_deploy_backup_is_a_verified_consistent_copy_and_failure_stops_the_deploy(): void
    {
        $root = sys_get_temp_dir().'/forms-ea5-'.uniqid();
        mkdir($root.'/app/database', 0777, true);
        mkdir($root.'/backups');
        $db = $root.'/app/database/database.sqlite';

        $source = new \PDO('sqlite:'.$db);
        $source->exec('PRAGMA journal_mode = WAL');
        $source->exec('create table t (id integer primary key, name text)');
        $source->exec("insert into t (name) values ('kept')");
        file_put_contents($root.'/app/.env', "APP_ENV=production\nDB_CONNECTION=sqlite\n");

        $run = $this->runDeployBackup($root.'/app', $root.'/backups');

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $this->assertStringContainsString('integrity_check ok', $run->getOutput());
        $copy = $root.'/backups/forms-pre-migrate-20261202T000000Z.sqlite';
        $this->assertFileExists($copy);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($copy)), -4));
        $this->assertSame('kept', (new \PDO('sqlite:'.$copy))->query('select name from t')->fetchColumn(), 'the copy holds the row that was only in the WAL');

        // A corrupt or missing database stops the deploy: non-zero, and nothing half-written is left behind.
        unlink($copy);
        file_put_contents($db, 'not a database');
        foreach (['-wal', '-shm'] as $suffix) {
            @unlink($db.$suffix);
        }
        $failed = $this->runDeployBackup($root.'/app', $root.'/backups');
        $this->assertNotSame(0, $failed->getExitCode());
        $this->assertFileDoesNotExist($copy);

        file_put_contents($root.'/app/.env', "DB_CONNECTION=sqlite\nDB_DATABASE=missing.sqlite\n");
        $this->assertNotSame(0, $this->runDeployBackup($root.'/app', $root.'/backups')->getExitCode());

        // Another database is copied too, or the deploy stops: never a quiet "skipped". (The copy itself is tried in mariadb.yml.)
        foreach (["DB_CONNECTION=mysql\nDB_PORT=1\nDB_DATABASE=forms\n", "DB_CONNECTION=pgsql\n"] as $settings) {
            file_put_contents($root.'/app/.env', $settings);
            $this->assertNotSame(0, $this->runDeployBackup($root.'/app', $root.'/backups')->getExitCode());
            $this->assertSame([], glob($root.'/backups/*'));
        }
    }
}
