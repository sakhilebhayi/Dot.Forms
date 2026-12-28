<?php

namespace App\Console\Commands;

use App\Support\Database\MariaDbDump;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use SQLite3;
use Throwable;

/**
 * Nightly copy of the production SQLite file, same shape as Dot.Central's
 * central:backup-database: the SQLite online backup API gives a consistent
 * copy even with writers active, and the newest N dated copies are kept.
 * On MariaDB the copy is forms-<time>.sql.gz (MariaDbDump), read back before it counts. The copy lands in
 * storage/backups, outside the web root; copying it off the host is a
 * separate step (see the deploy README).
 */
class BackupSqliteDatabase extends Command
{
    protected $signature = 'forms:backup-database {--keep=14 : How many dated copies to keep}';

    protected $description = 'Copy the database (SQLite or MariaDB) to storage/backups and keep the newest N copies.';

    public function handle(): int
    {
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return $this->backUpMariaDb($connection);
        }
        if ($driver !== 'sqlite') {
            // Never a success: every release would go on believing there is a copy.
            $this->error("There is no backup for a {$driver} database; nothing was backed up.");

            return self::FAILURE;
        }

        $source = (string) config('database.connections.sqlite.database');

        if ($source === ':memory:' || ! is_file($source)) {
            $this->warn("No SQLite file at {$source}; nothing to back up.");

            return self::SUCCESS;
        }

        if (($directory = $this->directory()) === null) {
            return self::FAILURE;
        }

        $target = $directory.'/forms-'.now()->format('Y-m-d').'.sqlite';

        DB::connection('sqlite')->getPdo();

        if (class_exists(SQLite3::class)) {
            $from = new SQLite3($source, SQLITE3_OPEN_READONLY);
            $to = new SQLite3($target);
            $copied = $from->backup($to);
            $to->close();
            $from->close();

            if (! $copied) {
                $this->error('SQLite backup API reported failure.');

                return self::FAILURE;
            }
        } elseif (! copy($source, $target)) {
            $this->error("Could not copy {$source} to {$target}.");

            return self::FAILURE;
        }

        $this->prune($directory, 'sqlite', max(1, (int) $this->option('keep')));

        $this->info('Backup written to '.$target.' ('.number_format((float) filesize($target)).' bytes)');

        return self::SUCCESS;
    }

    /** MariaDB: compressed SQL from the server's own dump tool, read back before it counts as a backup and before any older copy goes. */
    private function backUpMariaDb(string $connection): int
    {
        if (($directory = $this->directory()) === null) {
            return self::FAILURE;
        }
        $target = $directory.'/forms-'.now()->format('Y-m-d_His').'.sql.gz';
        $partial = $target.'.partial';

        try {
            $tables = array_map(fn (array $table): string => $table['name'], Schema::connection($connection)->getTables(DB::connection($connection)->getDatabaseName()));
            if ($tables === []) {
                throw new RuntimeException('the database has no tables');
            }
            MariaDbDump::write(DB::connection($connection)->getConfig(), $partial);
            if (($problem = MariaDbDump::problem($partial, $tables)) !== null) {
                throw new RuntimeException('the copy is not whole: '.$problem);
            }
            if (! rename($partial, $target)) {
                throw new RuntimeException("the checked copy could not be moved to {$target}");
            }
        } catch (Throwable $e) {
            @unlink($partial);
            $this->error('The database was not backed up: '.mb_substr($e->getMessage(), 0, 500));

            return self::FAILURE;
        }

        $this->prune($directory, 'sql.gz', max(1, (int) $this->option('keep')));
        $this->info('Backup written to '.$target.' ('.number_format((float) filesize($target)).' bytes, '.count($tables).' tables, read back to the end)');

        return self::SUCCESS;
    }

    private function directory(): ?string
    {
        $directory = storage_path('backups');

        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}.");

            return null;
        }

        return $directory;
    }

    private function prune(string $directory, string $extension, int $keep): void
    {
        $files = glob($directory.'/forms-*.'.$extension) ?: [];
        rsort($files);

        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }
}
