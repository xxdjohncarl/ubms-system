<?php

namespace App\Services\Database;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

class SqliteToPostgresImporter
{
    /**
     * @return array<string, int>
     */
    public function import(string $sourcePath, bool $dryRun = false): array
    {
        if (! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw new RuntimeException('The SQLite source file does not exist or is not readable.');
        }

        $source = new PDO('sqlite:'.$sourcePath, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $source->exec('PRAGMA query_only = ON');

        $integrity = $source->query('PRAGMA integrity_check')->fetchColumn();
        if ($integrity !== 'ok') {
            throw new RuntimeException('The SQLite source failed its integrity check.');
        }

        if ($source->query('PRAGMA foreign_key_check')->fetch(PDO::FETCH_ASSOC) !== false) {
            throw new RuntimeException('The SQLite source contains foreign-key violations.');
        }

        $sourceTables = $this->sourceTableNames($source);
        if (! in_array('migrations', $sourceTables, true)) {
            throw new RuntimeException('The SQLite source has no Laravel migrations table.');
        }

        $targetConnection = DB::connection('pgsql');
        $target = $targetConnection->getPdo();
        $targetTables = $this->targetTableNames($target);

        if ($sourceTables !== $targetTables) {
            throw new RuntimeException('SQLite and PostgreSQL table names differ; no records were imported.');
        }

        $this->assertMigrationHistoryMatches($source, $target);

        $sourceColumns = [];
        $targetColumns = [];
        foreach ($sourceTables as $table) {
            $sourceColumns[$table] = $this->sourceColumns($source, $table);
            $targetColumns[$table] = $this->targetColumns($target, $table);

            if (array_keys($sourceColumns[$table]) !== array_keys($targetColumns[$table])) {
                $sourceColumnNames = array_keys($sourceColumns[$table]);
                $targetColumnNames = array_keys($targetColumns[$table]);
                sort($sourceColumnNames);
                sort($targetColumnNames);

                if ($sourceColumnNames !== $targetColumnNames) {
                    throw new RuntimeException("Column names differ for table [{$table}]; no records were imported.");
                }
            }
        }

        $tableOrder = $this->tableOrder($source, $sourceTables);
        $this->assertForeignKeysMatch($source, $target, $sourceTables);
        $schema = (string) $target->query('SELECT current_schema()')->fetchColumn();
        $targetConnection->beginTransaction();

        try {
            $quotedTables = implode(', ', array_map($this->quoteIdentifier(...), $targetTables));
            $target->exec("LOCK TABLE {$quotedTables} IN ACCESS EXCLUSIVE MODE");

            foreach ($targetTables as $table) {
                if ($table !== 'migrations' && $this->targetRowCount($target, $table) !== 0) {
                    throw new RuntimeException("PostgreSQL table [{$table}] is not empty; no records were imported.");
                }
            }

            $sourceCounts = [];
            foreach ($sourceTables as $table) {
                $sourceCounts[$table] = $this->sourceRowCount($source, $table);
            }

            if ($dryRun) {
                $targetConnection->rollBack();

                return $sourceCounts;
            }

            $importedCounts = [];
            foreach ($tableOrder as $table) {
                if ($table === 'migrations') {
                    continue;
                }

                $rows = $this->sourceRows($source, $table);
                $importedCounts[$table] = $this->insertRows(
                    $target,
                    $table,
                    $rows,
                    $source,
                    $targetColumns[$table],
                );
            }

            $this->assertTargetForeignKeysAreValid($target);

            foreach ($importedCounts as $table => $importedCount) {
                if ($importedCount !== $sourceCounts[$table] || $this->targetRowCount($target, $table) !== $sourceCounts[$table]) {
                    throw new RuntimeException("Row-count verification failed for table [{$table}]; PostgreSQL changes were rolled back.");
                }
            }

            $this->resetSequences($target, $schema, $sourceTables);
            $targetConnection->commit();

            return $importedCounts;
        } catch (Throwable $exception) {
            if ($targetConnection->transactionLevel() > 0) {
                $targetConnection->rollBack();
            }

            throw $exception;
        }
    }

    private function assertTargetForeignKeysAreValid(PDO $target): void
    {
        $target->exec('SET CONSTRAINTS ALL IMMEDIATE');

        $unvalidatedConstraints = (int) $target->query(
            "SELECT COUNT(*) FROM pg_catalog.pg_constraint
            WHERE contype = 'f'
                AND connamespace = current_schema()::regnamespace
                AND NOT convalidated"
        )->fetchColumn();

        if ($unvalidatedConstraints > 0) {
            throw new RuntimeException('PostgreSQL contains unvalidated foreign-key constraints; no records were imported.');
        }
    }

    /**
     * @return list<string>
     */
    private function sourceTableNames(PDO $source): array
    {
        $statement = $source->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        $tables = $statement->fetchAll(PDO::FETCH_COLUMN);
        sort($tables, SORT_STRING);

        return $tables;
    }

    /**
     * @return list<string>
     */
    private function targetTableNames(PDO $target): array
    {
        $statement = $target->query(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY table_name"
        );
        $tables = $statement->fetchAll(PDO::FETCH_COLUMN);
        sort($tables, SORT_STRING);

        return $tables;
    }

    private function assertMigrationHistoryMatches(PDO $source, PDO $target): void
    {
        $sourceMigrations = $source->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
        $targetMigrations = $target->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
        sort($sourceMigrations, SORT_STRING);
        sort($targetMigrations, SORT_STRING);

        if ($sourceMigrations !== $targetMigrations) {
            throw new RuntimeException('The SQLite and PostgreSQL migration histories differ; no records were imported.');
        }
    }

    /**
     * @return array<string, true>
     */
    private function sourceColumns(PDO $source, string $table): array
    {
        $statement = $source->query('PRAGMA table_info('.$this->quoteIdentifier($table).')');
        $columns = [];

        while ($column = $statement->fetch(PDO::FETCH_ASSOC)) {
            $columns[$column['name']] = true;
        }

        return $columns;
    }

    /**
     * @return array<string, string>
     */
    private function targetColumns(PDO $target, string $table): array
    {
        $statement = $target->prepare(
            'SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position'
        );
        $statement->execute([$table]);
        $columns = [];

        while ($column = $statement->fetch(PDO::FETCH_ASSOC)) {
            $columns[$column['column_name']] = $column['data_type'];
        }

        return $columns;
    }

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function tableOrder(PDO $source, array $tables): array
    {
        $dependencies = array_fill_keys($tables, []);

        foreach ($tables as $table) {
            $statement = $source->query('PRAGMA foreign_key_list('.$this->quoteIdentifier($table).')');

            while ($foreignKey = $statement->fetch(PDO::FETCH_ASSOC)) {
                $parent = $foreignKey['table'];
                if ($parent !== $table && in_array($parent, $tables, true)) {
                    $dependencies[$table][$parent] = true;
                }
            }
        }

        $remaining = array_fill_keys($tables, true);
        $order = [];

        while ($remaining !== []) {
            $ready = [];
            foreach (array_keys($remaining) as $table) {
                if (array_intersect(array_keys($dependencies[$table]), array_keys($remaining)) === []) {
                    $ready[] = $table;
                }
            }

            if ($ready === []) {
                throw new RuntimeException('The SQLite schema contains cyclic table dependencies; no records were imported.');
            }

            foreach ($ready as $table) {
                $order[] = $table;
                unset($remaining[$table]);
            }
        }

        return $order;
    }

    /**
     * @param  list<string>  $tables
     */
    private function assertForeignKeysMatch(PDO $source, PDO $target, array $tables): void
    {
        $sourceForeignKeys = [];
        foreach ($tables as $table) {
            foreach ($this->sourceForeignKeys($source, $table) as $foreignKey) {
                $sourceForeignKeys[] = implode('|', [
                    $table,
                    $foreignKey['from'],
                    $foreignKey['table'],
                    $foreignKey['to'],
                    strtoupper($foreignKey['on_update']),
                    strtoupper($foreignKey['on_delete']),
                ]);
            }
        }

        $targetForeignKeys = $target->query(
            "SELECT table_name, column_name, foreign_table_name, foreign_column_name, update_rule, delete_rule
            FROM (
                SELECT
                    tc.table_name,
                    kcu.column_name,
                    ccu.table_name AS foreign_table_name,
                    ccu.column_name AS foreign_column_name,
                    rc.update_rule,
                    rc.delete_rule
                FROM information_schema.table_constraints AS tc
                JOIN information_schema.key_column_usage AS kcu
                    ON kcu.constraint_catalog = tc.constraint_catalog
                    AND kcu.constraint_schema = tc.constraint_schema
                    AND kcu.constraint_name = tc.constraint_name
                    AND kcu.table_schema = tc.table_schema
                    AND kcu.table_name = tc.table_name
                JOIN information_schema.constraint_column_usage AS ccu
                    ON ccu.constraint_catalog = tc.constraint_catalog
                    AND ccu.constraint_schema = tc.constraint_schema
                    AND ccu.constraint_name = tc.constraint_name
                    AND ccu.table_schema = tc.table_schema

                JOIN information_schema.referential_constraints AS rc
                    ON rc.constraint_catalog = tc.constraint_catalog
                    AND rc.constraint_schema = tc.constraint_schema
                    AND rc.constraint_name = tc.constraint_name
                WHERE tc.constraint_type = 'FOREIGN KEY'
                    AND tc.table_schema = current_schema()
            ) AS foreign_keys"
        );
        $targetForeignKeyRows = $targetForeignKeys->fetchAll(PDO::FETCH_ASSOC);
        $normalizedTargetForeignKeys = array_map(
            fn (array $foreignKey): string => implode('|', [
                $foreignKey['table_name'],
                $foreignKey['column_name'],
                $foreignKey['foreign_table_name'],
                $foreignKey['foreign_column_name'],
                strtoupper($foreignKey['update_rule']),
                strtoupper($foreignKey['delete_rule']),
            ]),
            $targetForeignKeyRows,
        );

        sort($sourceForeignKeys, SORT_STRING);
        sort($normalizedTargetForeignKeys, SORT_STRING);

        if ($sourceForeignKeys !== $normalizedTargetForeignKeys) {
            throw new RuntimeException(
                "Foreign-key constraints differ; no records were imported.\n"
                ."SQLite only: ".implode(', ', array_diff($sourceForeignKeys, $normalizedTargetForeignKeys))."\n"
                ."PostgreSQL only: ".implode(', ', array_diff($normalizedTargetForeignKeys, $sourceForeignKeys))
            );
        }
    }

    private function sourceRowCount(PDO $source, string $table): int
    {
        return (int) $source->query('SELECT COUNT(*) FROM '.$this->quoteIdentifier($table))->fetchColumn();
    }

    private function targetRowCount(PDO $target, string $table): int
    {
        return (int) $target->query('SELECT COUNT(*) FROM '.$this->quoteIdentifier($table))->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sourceRows(PDO $source, string $table): array
    {
        return $source->query('SELECT * FROM '.$this->quoteIdentifier($table))->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $targetColumns
     */
    private function insertRows(PDO $target, string $table, array $rows, PDO $source, array $targetColumns): int
    {
        if ($rows === []) {
            return 0;
        }

        $columns = array_keys($rows[0]);
        $quotedColumns = implode(', ', array_map($this->quoteIdentifier(...), $columns));
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $insert = $target->prepare(
            'INSERT INTO '.$this->quoteIdentifier($table)." ({$quotedColumns}) VALUES ({$placeholders})"
        );

        $foreignKeys = $this->sourceForeignKeys($source, $table);
        $selfReferences = array_values(array_filter(
            $foreignKeys,
            fn (array $foreignKey): bool => $foreignKey['table'] === $table,
        ));
        $pending = $rows;
        $imported = 0;
        $booleanColumns = array_keys(array_filter(
            $targetColumns,
            fn (string $type): bool => $type === 'boolean',
        ));

        while ($pending !== []) {
            $deferred = [];
            $progress = false;

            foreach ($pending as $row) {
                if ($this->hasPendingSelfReference($row, $pending, $selfReferences)) {
                    $deferred[] = $row;

                    continue;
                }

                $values = [];
                foreach ($columns as $column) {
                    $value = $row[$column];
                    if ($value !== null && in_array($column, $booleanColumns, true)) {
                        $value = $value ? 'true' : 'false';
                    }
                    $values[] = $value;
                }

                $insert->execute($values);
                $imported++;
                $progress = true;
            }

            if (! $progress) {
                throw new RuntimeException("Self-referencing rows in table [{$table}] contain a cycle; PostgreSQL changes were rolled back.");
            }

            $pending = $deferred;
        }

        return $imported;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array<string, mixed>>  $pending
     * @param  list<array<string, mixed>>  $selfReferences
     */
    private function hasPendingSelfReference(array $row, array $pending, array $selfReferences): bool
    {
        foreach ($selfReferences as $foreignKey) {
            $parentValue = $row[$foreignKey['from']];
            if ($parentValue === null) {
                continue;
            }

            foreach ($pending as $candidate) {
                if ((string) $candidate[$foreignKey['to']] === (string) $parentValue) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sourceForeignKeys(PDO $source, string $table): array
    {
        $statement = $source->query('PRAGMA foreign_key_list('.$this->quoteIdentifier($table).')');

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param  list<string>  $tables
     */
    private function resetSequences(PDO $target, string $schema, array $tables): void
    {
        foreach ($tables as $table) {
            $columns = $this->targetColumns($target, $table);
            if (! array_key_exists('id', $columns)) {
                continue;
            }

            $sequenceQuery = $target->prepare('SELECT pg_get_serial_sequence(?, ?)');
            $sequenceQuery->execute([$schema.'.'.$table, 'id']);
            $sequence = $sequenceQuery->fetchColumn();

            if (! is_string($sequence) || $sequence === '') {
                continue;
            }

            $setSequence = $target->prepare(
                'SELECT setval(CAST(? AS regclass), COALESCE(MAX("id"), 1), COUNT(*) > 0) FROM '.$this->quoteIdentifier($table)
            );
            $setSequence->execute([$sequence]);
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
