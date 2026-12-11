<?php

namespace App\Console\Commands;

use App\Services\Database\SqliteToPostgresImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('ubms:import-sqlite-to-postgres {source : Path to the verified SQLite backup} {--dry-run : Validate the source and empty PostgreSQL target without importing} {--force : Confirm the one-time import into an empty PostgreSQL database}')]
#[Description('Import a verified SQLite backup into an empty PostgreSQL database')]
class ImportSqliteToPostgres extends Command
{
    public function handle(SqliteToPostgresImporter $importer): int
    {
        if (config('database.default') !== 'pgsql') {
            $this->error('Set DB_CONNECTION=pgsql before running this import command.');

            return self::FAILURE;
        }

        if (! $this->option('dry-run') && ! $this->option('force') && ! $this->confirm(
            'This will copy all rows into an empty PostgreSQL database. Continue only after verifying the target is new and empty.'
        )) {
            $this->warn('Import cancelled; no database changes were made.');

            return self::FAILURE;
        }

        try {
            $counts = $importer->import((string) $this->argument('source'), (bool) $this->option('dry-run'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run passed. PostgreSQL schema and migration history match, and all non-migration tables are empty.');
        } else {
            $this->info('SQLite records were imported, row counts were verified, and PostgreSQL foreign keys passed validation.');
        }

        foreach ($counts as $table => $count) {
            if ($table !== 'migrations') {
                $this->line("{$table}: {$count}");
            }
        }

        return self::SUCCESS;
    }
}
