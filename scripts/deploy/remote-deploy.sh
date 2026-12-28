#!/bin/bash
# The remote half of deploy.yml's "Deploy the code" step. The workflow streams this file over ssh (bash -s) from the
# runner's checkout of the exact commit CI tested, so it is pinned like the rest of the release. It lives in a file because
# GitHub refuses to start a workflow whose run block holds expressions and exceeds 21,000 characters.
# Inputs arrive as environment variables on the ssh command line: DEPLOY_PATH, MODE, MIGRATE, REPO_URL, DEPLOY_SHA.
set -euo pipefail
cd "$DEPLOY_PATH"
PHP=php
DOCROOT="$(dirname "$DEPLOY_PATH")"
APPDIR="$(basename "$DEPLOY_PATH")"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

[ -f .env ] || { echo "::error::$DEPLOY_PATH has no .env. This pipeline updates a LIVE install; a first install needs its own bootstrap."; exit 1; }
[ -d public/build.incoming ] || { echo "::error::the staged frontend (public/build.incoming) is missing -- the upload step did not run."; exit 1; }

# ---- rollback copy, outside every web root; the newest three are kept
BACKUP="$HOME/dot-forms-$MODE-$STAMP.tgz"
tar czf "$BACKUP" --exclude=./vendor --exclude=./node_modules --exclude=./storage/logs --exclude=./public/build --exclude=./public/build.incoming .
chmod 600 "$BACKUP"
ls -1t "$HOME"/dot-forms-*.tgz | tail -n +4 | xargs -r rm -f
echo "== Rollback copy: $BACKUP ($(du -h "$BACKUP" | cut -f1))  [restore: stop writes, tar xzf it over $DEPLOY_PATH]"

# ---- consistent SQLite backup (EA-5, O-01)
# Taken inside maintenance mode and BEFORE the code or any migration changes, with SQLite's own VACUUM INTO (one
# consistent snapshot, never a plain copy of a WAL-mode file), then verified with PRAGMA integrity_check. It is
# standalone PHP: it reads nothing from the application, so it behaves the same whichever release is on the host.
# A failed backup stops the deploy, the site is brought back up and nothing else has changed. Kept outside every
# web root, owner-only, the newest five.
pre_migration_backup() {
  local DIR="$HOME/dot-forms-db-backups"
  mkdir -p "$DIR" && chmod 700 "$DIR" || return 1
  DEPLOY_PATH="$DEPLOY_PATH" BACKUP_DIR="$DIR" STAMP="$STAMP" $PHP <<'PHPBACKUP'
<?php
$app = getenv('DEPLOY_PATH');
$env = [];
foreach (@file($app.'/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if (preg_match('/^\s*(DB_[A-Z]+)\s*=\s*(.*)$/', $line, $m)) {
        $value = trim(preg_replace('/\s+#.*$/', '', rtrim($m[2], "\r")));
        $env[$m[1]] = trim($value, "\"'");
    }
}
if (in_array($env['DB_CONNECTION'] ?? '', ['mysql', 'mariadb'], true)) {
    // MariaDB: the server's own dump tool, inside one transaction, read back to the end and checked for every table.
    $target = getenv('BACKUP_DIR').'/forms-pre-migrate-'.getenv('STAMP').'.sql.gz';
    $options = $target.'.cnf';
    umask(0077);
    try {
        $name = $env['DB_DATABASE'] ?? '';
        $at = ($env['DB_SOCKET'] ?? '') !== '' ? 'unix_socket='.$env['DB_SOCKET'] : 'host='.($env['DB_HOST'] ?? '127.0.0.1').';port='.($env['DB_PORT'] ?? '3306');
        $server = new PDO("mysql:$at;dbname=$name", $env['DB_USERNAME'] ?? '', $env['DB_PASSWORD'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]);
        $missing = array_flip($server->query("select table_name from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN));
        $count = count($missing);
        if ($count === 0) {
            throw new RuntimeException('the database has no tables');
        }
        // The password goes through a file only this user can read, never on the command line.
        $lines = "[client]\n";
        foreach (['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_SOCKET' => 'socket', 'DB_USERNAME' => 'user', 'DB_PASSWORD' => 'password'] as $from => $to) {
            $lines .= ($env[$from] ?? '') !== '' ? $to.'="'.addcslashes($env[$from], "\\\"")."\"\n" : '';
        }
        file_put_contents($options, $lines);
        $dump = proc_open(['mariadb-dump', '--defaults-extra-file='.$options, '--single-transaction', '--quick', '--routines', '--triggers', '--hex-blob', '--no-tablespaces', '--default-character-set=utf8mb4', $name], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if (! is_resource($dump)) {
            throw new RuntimeException('mariadb-dump could not be started');
        }
        $zip = gzopen($target, 'wb6');
        while (! feof($pipes[1])) {
            $bytes = (string) fread($pipes[1], 262144);
            if (gzwrite($zip, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('the disk did not take the whole copy');
            }
        }
        gzclose($zip);
        fclose($pipes[1]);
        if (($code = proc_close($dump)) !== 0) {
            throw new RuntimeException('mariadb-dump stopped with code '.$code);
        }
        $last = '';
        for ($zip = gzopen($target, 'rb'); ($line = @gzgets($zip)) !== false;) {
            if (preg_match('/^CREATE TABLE `(.+)` \($/', rtrim($line), $m)) {
                unset($missing[$m[1]]);
            }
            $last = trim($line) !== '' ? $line : $last;
        }
        if (strncmp($last, '-- Dump completed', 17) !== 0 || $missing !== []) {
            throw new RuntimeException('the copy is not whole');
        }
    } catch (Throwable $e) {
        @unlink($options);
        @unlink($target);
        fwrite(STDERR, 'database backup failed: '.$e->getMessage()."\n");
        exit(1);
    }
    @unlink($options);
    chmod($target, 0600);
    $old = glob(getenv('BACKUP_DIR').'/forms-pre-migrate-*.sql.gz') ?: [];
    rsort($old);
    foreach (array_slice($old, 5) as $file) {
        @unlink($file);
    }
    printf("== database backup: %s (%s bytes, %d tables, read back to the end)\n", $target, number_format(filesize($target), 0, '', ''), $count);
    exit(0);
}
if (($env['DB_CONNECTION'] ?? 'sqlite') !== 'sqlite') {
    fwrite(STDERR, "database backup: there is none for this DB_CONNECTION\n");
    exit(1);
}
$db = $env['DB_DATABASE'] ?? '';
if ($db === '') {
    $db = $app.'/database/database.sqlite';
} elseif ($db[0] !== '/') {
    $db = $app.'/'.$db;
}
if ($db === ':memory:' || ! is_file($db)) {
    fwrite(STDERR, "database backup: no SQLite file at $db\n");
    exit(1);
}
$target = getenv('BACKUP_DIR').'/forms-pre-migrate-'.getenv('STAMP').'.sqlite';
try {
    $source = new PDO('sqlite:'.$db);
    $source->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $source->exec('PRAGMA busy_timeout = 30000');
    $source->exec('VACUUM INTO '.$source->quote($target));
    $copy = new PDO('sqlite:'.$target);
    $copy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $check = $copy->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
    if ($check !== ['ok']) {
        throw new RuntimeException('integrity_check said: '.implode('; ', array_slice($check, 0, 3)));
    }
    $tables = fn (PDO $c) => (int) $c->query("select count(*) from sqlite_master where type = 'table'")->fetchColumn();
    if ($tables($source) !== $tables($copy)) {
        throw new RuntimeException('the copy has a different number of tables');
    }
} catch (Throwable $e) {
    @unlink($target);
    fwrite(STDERR, 'database backup failed: '.$e->getMessage()."\n");
    exit(1);
}
chmod($target, 0600);
$old = glob(getenv('BACKUP_DIR').'/forms-pre-migrate-*.sqlite') ?: [];
rsort($old);
foreach (array_slice($old, 5) as $file) {
    @unlink($file);
}
printf("== database backup: %s (%s bytes, integrity_check ok)\n", $target, number_format(filesize($target), 0, '', ''));
PHPBACKUP
}

# ---- application-folder guard
# The application folder (the one that holds artisan, .env, database/, storage/, vendor/) sits inside the docroot,
# beside public/. Where it has no `.htaccess` that denies access, the web server serves it: on 2026-10-20 four
# platforms answered 200 for database/database.sqlite, storage/logs/laravel.log, composer files and
# vendor/autoload.php. This writes the deny file the same way the manual app-folder-guard.yml workflow does.
# It runs BEFORE any `artisan down` and can never fail the deploy: the body is a subshell with `set +e`, and
# every outcome (including a failed write) is one line in the log. This repo TRACKS a root .htaccess, so
# `git reset --hard` below puts the repository's copy back: the guard is written again right after the code step.
guard_app_folder() (
  set +e
  F="$DEPLOY_PATH/.htaccess"
  # Once the subdomain's document root is <app>/public (the docroot move, InfoDot docs S-2e) the app
  # folder is not served at all, and a deny file in it would block the whole site: do not write one.
  # The host's own answer decides; a marker file is the fallback if the lookup fails.
  APP_REAL="$(cd "$DEPLOY_PATH" 2>/dev/null && pwd -P)" || APP_REAL=""
  CURRENT_DOCROOT="$(uapi --output=json DomainInfo single_domain_data domain=forms.infodot.co.za 2>/dev/null | sed -n 's/.*"documentroot" *: *"\([^"]*\)".*/\1/p' | head -1)"
  if [ -n "$APP_REAL" ] && { [ "$CURRENT_DOCROOT" = "$APP_REAL/public" ] || [ -f "$DEPLOY_PATH/.docroot-is-public" ]; }; then
    echo "== app-folder guard: skipped (the document root is $APP_REAL/public; the app folder is not served)"
    exit 0
  fi
  if [ ! -f "$DEPLOY_PATH/artisan" ]; then echo "== App-folder guard: skipped (no artisan in $DEPLOY_PATH)"; exit 0; fi
  # An app folder directly in the home folder may itself BE the docroot: denying it would take the site down.
  if [ "$(dirname "$DEPLOY_PATH")" = "$HOME" ]; then echo "== App-folder guard: skipped ($DEPLOY_PATH is directly in the home folder, it may be the docroot)"; exit 0; fi
  if [ -f "$F" ] && grep -q 'Require all denied' "$F"; then
    echo "== App-folder guard: already present"
  elif [ -f "$F" ]; then
    if cp "$F" "$F.before-guard" && printf '\n# Dot: the application folder is never served.\nRequire all denied\n' >> "$F"; then
      echo "== App-folder guard: appended to the existing .htaccess (original kept as .htaccess.before-guard)"
    else
      echo "::warning::App-folder guard: could not append to $F (deploy continues)"
    fi
  else
    if printf '# Dot: the application folder is never served.\nRequire all denied\n' > "$F"; then
      echo "== App-folder guard: written (new .htaccess)"
    else
      echo "::warning::App-folder guard: could not write $F (deploy continues)"
    fi
  fi
  exit 0
)
guard_app_folder || true

# ---- pin the release to the commit this run was dispatched on (EA-5, O-02)
# CI and the frontend build ran on $DEPLOY_SHA, so the host installs exactly that commit, never whatever origin/main
# has become since. It must be on main (the confirm job already refuses other refs); checked here too, before maintenance mode.
verify_pinned_commit() {
  case "${DEPLOY_SHA:-}" in
    [0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f]*) ;;
    *) echo "::error::DEPLOY_SHA is missing or malformed; refusing to deploy an unpinned release."; exit 1 ;;
  esac
  git cat-file -e "${DEPLOY_SHA}^{commit}" 2>/dev/null || { echo "::error::commit ${DEPLOY_SHA:0:7} is not on the host after fetching main."; exit 1; }
  git merge-base --is-ancestor "$DEPLOY_SHA" origin/main || { echo "::error::commit ${DEPLOY_SHA:0:7} is not on main; refusing to deploy it."; exit 1; }
}

# A failed backup brings the site back up: nothing but maintenance mode has changed yet.
backup_or_abort() {
  if ! pre_migration_backup; then
    $PHP artisan up || true
    echo "::error::The database backup failed, so the deploy stopped BEFORE changing anything. The site was brought back up on the previous release."
    exit 1
  fi
}

# A failure leaves the site exactly as it is -- DOWN if maintenance
# mode had started -- and says which, with the way back.
trap 'if [ -f storage/framework/down ]; then echo "::error::The deploy failed AFTER maintenance mode started. The site was left DOWN on purpose. Rollback copy: $BACKUP. Inspect with server-logs.yml and run again, or restore the copy and run: php artisan up"; else echo "::error::The deploy failed BEFORE maintenance mode started; the site is still serving the previous release. Rollback copy: $BACKUP."; fi' ERR

# Git hooks on the host never run during a release. The Forms host's old
# checkout carries a Git LFS post-checkout hook but no git-lfs, so the
# first adopt died on `git checkout` AFTER maintenance mode started.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null

# ---- code
if [ ! -d .git ]; then
  if [ "$MODE" != "adopt" ]; then
    echo "::error::$DEPLOY_PATH is not a git checkout yet. Run drift.yml, read it, then run this workflow once with confirm=adopt."; exit 1
  fi
  git init -q
  git remote add origin "$REPO_URL"
  git fetch -q origin main
  verify_pinned_commit
  $PHP artisan down --retry=30 || true
  backup_or_abort
  git reset -q "$DEPLOY_SHA"
  echo "== Tracked files that differ on the host (replaced by main; copies are in the rollback tar):"
  git status --short | grep -v '^??' || echo "   (none)"
  git checkout -q -- .
  git checkout -q -B main "$DEPLOY_SHA"
else
  echo "== Current release: $(git rev-parse --short HEAD)"
  if [ "$MODE" = "adopt" ]; then
    # The folder is already a checkout, but of the host's own history
    # (commits that were never pushed). Keep that history on a branch
    # before main replaces the files, so nothing is lost even if the
    # rollback copy is later deleted.
    KEEP="host-before-adopt-$STAMP"
    git branch -f "$KEEP" HEAD
    echo "== Host history kept on local branch $KEEP (also inside the rollback copy)."
    echo "== Remote before: $(git remote get-url origin 2>/dev/null | sed 's#//[^@/]*@#//#' || echo none)"
    if git remote get-url origin >/dev/null 2>&1; then git remote set-url origin "$REPO_URL"; else git remote add origin "$REPO_URL"; fi
    echo "== Tracked files that differ or are deleted on the host (replaced by main; copies are in the rollback tar):"
    git status --short | grep -v '^??' | head -40 || echo "   (none)"
  fi
  git fetch -q origin main
  verify_pinned_commit
  $PHP artisan down --retry=30 || true
  backup_or_abort
  git reset --hard "$DEPLOY_SHA"
  git checkout -q -B main "$DEPLOY_SHA"
fi
[ "$(git rev-parse HEAD)" = "$DEPLOY_SHA" ] || { echo "::error::the host is on $(git rev-parse --short HEAD), not the pinned commit ${DEPLOY_SHA:0:7}"; exit 1; }
echo "== Code: $(git rev-parse --short HEAD) (pinned: the commit CI tested)"
# The repository tracks a root .htaccess, so the reset above replaced the guard with the repository's copy:
# put it back now (tolerant, see guard_app_folder above).
guard_app_folder || true

# ---- files on the host that main does not have
# Untracked files survive a takeover on purpose (.env, uploads, local
# state), so say what they are instead of only counting them.
UNTRACKED="$(git ls-files --others --exclude-standard | grep -vE '^(storage/|bootstrap/cache/|public/build|database/[^/]*[.]sqlite)' || true)"
if [ -n "$UNTRACKED" ]; then
  echo "== Files on the host that main does not have (kept; first 40):"
  printf '%s\n' "$UNTRACKED" | head -40 | sed 's/^/   /'
fi
# A host-only MIGRATION is the exception: `migrate` would run it next to
# main's own files. On the real Dot.Projects host a leftover
# 2026_06_27_000001_create_projects_table sorts before main's
# create_projects migration, which is not guarded by hasTable, so a
# normal deploy would fail AFTER maintenance mode started (reproduced on a
# fake host). Move such files aside, never delete them; they are also
# in the rollback copy.
ORPHANS="$(git ls-files --others --exclude-standard -- database/migrations || true)"
if [ -n "$ORPHANS" ]; then
  QUARANTINE="$HOME/dot-forms-quarantine-$STAMP"
  mkdir -p "$QUARANTINE"
  printf '%s\n' "$ORPHANS" | while IFS= read -r f; do mv "$f" "$QUARANTINE/"; done
  echo "== Moved host-only migration file(s) aside (not in main; they would run beside main's own):"
  printf '%s\n' "$ORPHANS" | sed 's/^/   /'
  echo "   now in $QUARANTINE"
fi

composer install --no-interaction --optimize-autoloader --no-dev

# ---- production invariants
# APP_DEBUG=true makes any error, even a harmless 405, answer every
# visitor with a ~840 KB debug page (ecosystem audit D9). Forced off
# BEFORE the config cache is built so a hand-edited .env cannot put
# it back.
if grep -q '^APP_DEBUG=' .env; then
  sed -i 's/^APP_DEBUG=.*/APP_DEBUG=false/' .env
else
  printf '\nAPP_DEBUG=false\n' >> .env
fi
echo "== APP_DEBUG forced to false: $(grep '^APP_DEBUG=' .env | tail -1)"
# Not changed here (it can alter behaviour), but never silent.
if grep -q '^APP_ENV=local' .env; then echo "::warning::APP_ENV=local in the production .env; set it to production."; fi
if grep -qE '^APP_URL=http://' .env; then echo "::warning::APP_URL is http://, not https://; set it to the https address."; fi
# This host is cPanel shared hosting: one SQLite file, no Redis, no
# websocket server, and the only worker is the cron `queue:work`. A
# .env that selects anything else cannot work here, so say so. Warn
# only, never change: a wrong guess about the host would be worse.
# An unset key falls back to the config default, which is the right one.
env_value() { { grep -E "^$1=" .env || true; } | tail -n 1 | cut -d= -f2- | sed -e 's/[[:space:]]*#.*$//' -e 's/[[:space:]]*$//' -e "s/^['\"]//" -e "s/['\"]\$//" | tr -d '\r' | tr '[:upper:]' '[:lower:]'; }
INV_DB="$(env_value DB_CONNECTION)"
INV_BROADCAST="$(env_value BROADCAST_CONNECTION)"
INV_QUEUE="$(env_value QUEUE_CONNECTION)"
INV_SESSION="$(env_value SESSION_DRIVER)"
INV_CACHE="$(env_value CACHE_STORE)"
case "$INV_DB" in ""|sqlite|mysql|mariadb) ;; *) echo "::warning::DB_CONNECTION=$INV_DB in the production .env; this host has SQLite and MariaDB.";; esac
case "$INV_BROADCAST" in reverb|pusher|ably) echo "::warning::BROADCAST_CONNECTION=$INV_BROADCAST in the production .env; this host has no websocket server. Set BROADCAST_CONNECTION=null."; esac
case "$INV_QUEUE" in sync) echo "::warning::QUEUE_CONNECTION=sync in the production .env; jobs would run inside the web request. Set QUEUE_CONNECTION=database (cron drains it).";; redis) echo "::warning::QUEUE_CONNECTION=redis in the production .env; this host has no Redis. Set QUEUE_CONNECTION=database."; esac
if [ "$INV_SESSION" = "redis" ]; then echo "::warning::SESSION_DRIVER=redis in the production .env; this host has no Redis. Set SESSION_DRIVER=database."; fi
# EA-5 (S-13): with the central sign-in off, the local login and reset forms are live. Say so; the owner decides.
if [ "$(env_value DOTSSO_ENABLED)" != "true" ]; then echo "::warning::DOTSSO_ENABLED is not true in the production .env; the local login and password-reset forms are live. Confirm that is intended (InfoDot is meant to be the only sign-in)."; fi
if [ "$INV_CACHE" = "redis" ]; then echo "::warning::CACHE_STORE=redis in the production .env; this host has no Redis. Set CACHE_STORE=database."; fi

# ---- frontend: swap the staged build in, keep the docroot copy in step
# public/build is gitignored, so git never refreshes it. The docroot
# may serve its own build/ (a symlink, or on this host sometimes a
# separate copy: Dot.Doc 404'd assets for days that way), and the
# browser reads THAT one while @vite reads this app's manifest.
rm -rf public/build.old
[ -d public/build ] && mv public/build public/build.old
mv public/build.incoming public/build
rm -rf public/build.old
# public/hot is written by `npm run dev` and makes @vite() point every
# page at a dev server (http://[::1]:5173) that no visitor can reach.
# It is gitignored, so git never removes it, and a hand-uploaded tree
# can carry one onto the host. Production never runs a dev server.
if [ -e public/hot ]; then rm -f public/hot; echo "== removed a stray public/hot (the Vite dev-server marker)"; fi
LINK="$DOCROOT/build"
if [ -L "$LINK" ]; then
  echo "== docroot build/ is a symlink; nothing to copy"
elif [ -d "$LINK" ]; then
  rsync -a --delete public/build/ "$LINK/"
  echo "== docroot build/ is a real directory; mirrored from public/build"
else
  ln -s "$APPDIR/public/build" "$LINK"
  echo "== docroot build/ did not exist; linked to $APPDIR/public/build"
fi

# ---- the shared Dot UI (public/dot-ui) lives in public/ but is served from the docroot
# While the docroot is the folder above the app (not <app>/public) Apache serves ITS copies, which git never
# refreshes: the search pill's CSS, the switcher's CSS/JS and the logos would 404. Mirror them. Skipped once
# the document root is <app>/public. Never fails the deploy.
mirror_dot_ui() (
  set +e
  APP_REAL="$(pwd -P)"
  CURRENT_DOCROOT="$(uapi --output=json DomainInfo single_domain_data domain=forms.infodot.co.za 2>/dev/null | sed -n 's/.*"documentroot" *: *"\([^"]*\)".*/\1/p' | head -1)"
  if [ "$CURRENT_DOCROOT" = "$APP_REAL/public" ] || [ -f "$DEPLOY_PATH/.docroot-is-public" ]; then
    echo "== docroot dot-ui/: skipped (the document root is $APP_REAL/public)"
    exit 0
  fi
  if [ -d public/dot-ui ] && [ ! -L "$DOCROOT/dot-ui" ]; then
    mkdir -p "$DOCROOT/dot-ui" && rsync -a --delete public/dot-ui/ "$DOCROOT/dot-ui/" && echo "== docroot dot-ui/ mirrored" || echo "::warning::docroot dot-ui/ could not be mirrored (deploy continues)"
  fi
  exit 0
)
mirror_dot_ui || true

# ---- database
echo "== Pending migrations:"
$PHP artisan migrate:status --pending 2>&1 | tail -25 || true
if [ "$MIGRATE" = "yes" ]; then
  $PHP artisan migrate --force
else
  echo "== Migrations NOT run (takeover). Read the list above; the next confirm=deploy runs them, or re-run with migrate=migrate."
fi

# Targeted clears, NOT optimize:clear: that also empties the cache
# store, which here is the database. If the host database lacks the
# cache table the deploy would crash with the site in maintenance
# mode (found by running this script against a fake host), and a
# release has no business flushing sessions' companions anyway.
$PHP artisan config:clear
$PHP artisan route:clear
$PHP artisan view:clear
$PHP artisan event:clear
# EA-5 (O-06): no env() call remains outside config/ (a test fails the build if one returns), so the config can be
# cached. If caching ever fails the release carries on uncached rather than leaving the site down.
$PHP artisan config:cache || { echo "::warning::config:cache failed; the release continues with the config uncached"; $PHP artisan config:clear; }
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache

# ---- public/storage -> ../storage/app/public
# User uploads are served from public/storage. A symlink left over from an earlier location (an absolute path
# that no longer exists) answers 404 for every upload, and it breaks outright once the document root becomes
# <app>/public. This points the link at the relative target `artisan storage:link` creates, repairs a broken or
# misdirected link, and leaves a correct one alone. It NEVER removes a real directory or file called storage
# (that is warned about and left as it is) and can never fail the deploy: the body is a subshell with `set +e`.
ensure_storage_link() (
  set +e
  TARGET="../storage/app/public"
  LINK="public/storage"
  if ! mkdir -p storage/app/public 2>/dev/null; then echo "::warning::storage link: could not create storage/app/public (deploy continues)"; exit 0; fi
  if [ ! -d public ]; then echo "== storage link: skipped (no public/ folder)"; exit 0; fi
  if [ -L "$LINK" ]; then
    CUR="$(readlink "$LINK")"
    if [ -d "$LINK" ] && [ "$(cd -P "$LINK" 2>/dev/null && pwd -P)" = "$(cd -P storage/app/public && pwd -P)" ]; then
      echo "== storage link: ok ($LINK -> $CUR)"
    elif ln -sfn "$TARGET" "$LINK"; then
      echo "== storage link: repaired ($LINK pointed at $CUR, now $TARGET)"
    else
      echo "::warning::storage link: could not repair $LINK (it points at $CUR); uploads may not be served (deploy continues)"
    fi
  elif [ -d "$LINK" ]; then
    echo "::warning::storage link: skipped (real directory) -- $LINK is a real directory, not a symlink; left as it is. Move its files into storage/app/public and remove it by hand to serve uploads from there."
  elif [ -e "$LINK" ]; then
    echo "::warning::storage link: skipped (real file) -- $LINK is a file, not a symlink; left as it is."
  elif ln -s "$TARGET" "$LINK"; then
    echo "== storage link: created ($LINK -> $TARGET)"
  else
    echo "::warning::storage link: could not create $LINK (deploy continues)"
  fi
  exit 0
)
ensure_storage_link || true

$PHP artisan up
trap - ERR
echo "== Deployed: $(git rev-parse --short HEAD)"
