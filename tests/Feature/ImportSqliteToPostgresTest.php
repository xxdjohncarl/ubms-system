<?php

namespace Tests\Feature;

use Tests\TestCase;

class ImportSqliteToPostgresTest extends TestCase
{
    public function test_import_is_refused_when_the_default_connection_is_not_postgres(): void
    {
        config(['database.default' => 'sqlite']);

        $this->artisan('ubms:import-sqlite-to-postgres', [
            'source' => 'missing-backup.sqlite',
            '--force' => true,
        ])
            ->expectsOutput('Set DB_CONNECTION=pgsql before running this import command.')
            ->assertExitCode(1);
    }

    public function test_import_is_refused_when_the_source_backup_is_missing(): void
    {
        config(['database.default' => 'pgsql']);

        $this->artisan('ubms:import-sqlite-to-postgres', [
            'source' => 'missing-backup.sqlite',
            '--force' => true,
        ])
            ->expectsOutput('The SQLite source file does not exist or is not readable.')
            ->assertExitCode(1);
    }
}
