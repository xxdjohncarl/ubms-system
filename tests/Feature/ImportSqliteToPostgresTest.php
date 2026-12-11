<?php

namespace Tests\Feature;

use PDO;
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

    public function test_import_is_refused_when_the_source_has_foreign_key_violations(): void
    {
        $sourcePath = tempnam(sys_get_temp_dir(), 'ubms-import-');

        try {
            $source = new PDO('sqlite:'.$sourcePath);
            $source->exec('PRAGMA foreign_keys = OFF');
            $source->exec('CREATE TABLE migrations (migration TEXT NOT NULL, batch INTEGER NOT NULL)');
            $source->exec('CREATE TABLE parent_items (id INTEGER PRIMARY KEY)');
            $source->exec('CREATE TABLE child_items (parent_id INTEGER REFERENCES parent_items (id))');
            $source->exec('INSERT INTO child_items (parent_id) VALUES (99)');
            $source = null;

            config(['database.default' => 'pgsql']);

            $this->artisan('ubms:import-sqlite-to-postgres', [
                'source' => $sourcePath,
                '--force' => true,
            ])
                ->expectsOutput('The SQLite source contains foreign-key violations.')
                ->assertExitCode(1);
        } finally {
            if (is_file($sourcePath)) {
                unlink($sourcePath);
            }
        }
    }
}
