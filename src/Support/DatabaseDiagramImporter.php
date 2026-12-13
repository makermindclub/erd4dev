<?php

namespace Makermind\Erd4dev\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/** Reads schema metadata only. Never reads application rows or executes imported DDL. */
final class DatabaseDiagramImporter
{
    public function connections(): array
    {
        $connections = [];
        $allowed = config('erd.import_connections') ?? [config('database.default')];
        foreach (config('database.connections', []) as $name => $settings) {
            $configured = ! empty($settings['database']) || ! empty($settings['url'])
                || (($settings['driver'] ?? '') === 'oracle' && (! empty($settings['service_name']) || ! empty($settings['tns'])));
            if (! in_array($name, $allowed, true)
                || ! $configured) {
                continue;
            }
            if (in_array($settings['driver'] ?? '', ['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv', 'oracle'], true)) {
                $connections[$name] = $settings['driver'];
            }
        }

        return $connections;
    }

    public function import(string $connection, ?string $database = null): array
    {
        return $this->usingDatabase($connection, $database, fn ($db) => $this->importConnection($db, $connection));
    }

    public function databases(string $connection): array
    {
        $this->assertConnection($connection);
        $db = $this->read(fn () => DB::connection($connection));
        $driver = $db->getDriverName();
        if (in_array($driver, ['sqlite', 'oracle'], true)) return [];
        $sql = match ($driver) {
            'pgsql' => "select datname as name from pg_database where datallowconn and not datistemplate and has_database_privilege(datname, 'CONNECT') order by datname limit 250",
            'sqlsrv' => 'select top (250) name from sys.databases where state = 0 and HAS_DBACCESS(name) = 1 order by name',
            default => 'select schema_name as name from information_schema.schemata order by schema_name limit 250',
        };
        return array_column($this->read(fn () => $db->select($sql)), 'name');
    }

    public function catalog(string $connection, ?string $database = null): array
    {
        return $this->usingDatabase($connection, $database, fn ($db) => $this->catalogConnection($db));
    }

    public function catalogConnection(Connection $database): array
    {
        $driver = $database->getDriverName();
        $schema = $this->read(fn () => $driver === 'oracle' ? new OracleSchemaReader($database) : $database->getSchemaBuilder());
        $namespace = in_array($driver, ['mysql', 'mariadb'], true) ? $database->getDatabaseName() : null;
        $tables = $this->read(fn () => $schema->getTables($namespace));
        if (count($tables) > 250) throw new InvalidArgumentException('Limit: 250 tables per import.');
        $names = [];
        foreach ($tables as $table) {
            $qualified = $table['schema_qualified_name'] ?? $table['name'];
            $names[] = in_array($table['schema'] ?? null, [null, 'main', 'public', 'dbo'], true)
                || in_array($driver, ['mysql', 'mariadb', 'oracle'], true) ? $table['name'] : $qualified;
        }
        sort($names, SORT_STRING);
        return $names;
    }

    private function assertConnection(string $connection): void
    {
        if (!array_key_exists($connection, $this->connections())) throw new InvalidArgumentException('Select a connection configured in Laravel.');
    }

    private function usingDatabase(string $connection, ?string $database, callable $operation): array
    {
        $this->assertConnection($connection);
        if ($database !== null && $database !== '' && (strlen($database) > 128 || str_contains($database, "'") || preg_match('/[;\\\\\x00-\x1f]/', $database))) {
            throw new InvalidArgumentException('Choose a valid database name from this connection.');
        }
        $db = $this->read(fn () => DB::connection($connection));
        if ($database === null || $database === '' || $database === $db->getDatabaseName()) return $operation($db);
        if (!in_array($database, $this->databases($connection), true)) throw new InvalidArgumentException('Choose an accessible database from this connection.');
        $config = $db->getConfig(); unset($config['url'], $config['name']); $config['database'] = $database;
        $temporary = 'erd_catalog_'.bin2hex(random_bytes(12));
        try { return $operation($this->read(fn () => DB::connectUsing($temporary, $config))); }
        finally { DB::purge($temporary); }
    }

    public function importConnection(Connection $database, string $connection): array
    {
        $dialect = $database->getDriverName() === 'mariadb' ? 'mysql' : $database->getDriverName();
        $schema = $this->read(fn () => $dialect === 'oracle' ? new OracleSchemaReader($database) : $database->getSchemaBuilder());
        // Laravel's MySQL table listing without a schema includes other visible databases.
        $namespace = $dialect === 'mysql' ? $database->getDatabaseName() : null;
        $tables = $this->read(fn () => $schema->getTables($namespace));
        if (count($tables) > 250) {
            throw new InvalidArgumentException('Limit: 250 tables per import.');
        }
        $names = [];
        foreach ($tables as $table) {
            $namespace = $table['schema'] ?? null;
            $qualified = $table['schema_qualified_name'] ?? $table['name'];
            $names[$qualified] = in_array($namespace, [null, 'main', 'public', 'dbo'], true) || in_array($dialect, ['mysql', 'oracle'], true)
                ? $table['name'] : $qualified;
        }
        $quote = static fn (string $name): string => '"'.str_replace('"', '""', $name).'"';
        $definitionsByTable = [];
        $foreignKeys = [];
        $uniqueKeys = [];
        $metadata = [];
        $warnings = [];
        foreach ($tables as $table) {
            $qualified = $table['schema_qualified_name'] ?? $table['name'];
            $name = $names[$qualified];
            $definitions = [];
            $metadata[$name] = [];
            $uniqueKeys[$name] = [];
            foreach ($this->read(fn () => $schema->getColumns($qualified)) as $column) {
                $definitions[] = $quote($column['name']).' '.($column['type'] ?: 'text').($column['nullable'] ? ' NULL' : ' NOT NULL');
                $metadata[$name][$column['name']] = $column;
            }
            $partialIndexes = $dialect === 'sqlite' ? array_column($this->read(fn () => $database->select(
                'select lower(name) as name from pragma_index_list(?, ?) where partial = 1 and "unique" = 1',
                [$table['name'], $table['schema'] ?? 'main'],
            )), 'name') : [];
            foreach ($this->read(fn () => $schema->getIndexes($qualified)) as $index) {
                if (! ($index['primary'] || $index['unique'])) {
                    continue;
                }
                if (in_array($index['name'], $partialIndexes, true)) {
                    $warnings[] = 'Partial UNIQUE index '.$index['name'].' on '.$name.' was omitted.';

                    continue;
                }
                if (empty($index['columns']) || in_array(null, $index['columns'], true) || in_array('', $index['columns'], true)) {
                    throw new InvalidArgumentException('Expression indexes are not supported by the editor.');
                }
                $uniqueKeys[$name][] = $index['columns'];
                $definitions[] = ($index['primary'] ? 'PRIMARY KEY' : 'UNIQUE').' ('.implode(', ', array_map($quote, $index['columns'])).')';
            }
            foreach ($this->read(fn () => $schema->getForeignKeys($qualified)) as $key) {
                $foreignKeys[] = ['source' => $name, 'schema' => $table['schema'] ?? null, 'key' => $key];
            }
            $definitionsByTable[$name] = $definitions;
        }
        $claimedColumns = [];
        $seenForeignKeys = [];
        foreach ($foreignKeys as ['source' => $source, 'schema' => $sourceSchema, 'key' => $key]) {
            $targetSchema = $key['foreign_schema'] ?? $sourceSchema;
            $qualifiedTarget = $targetSchema ? $targetSchema.'.'.$key['foreign_table'] : $key['foreign_table'];
            // A cross-database reference must never resolve to a same-named local table.
            $target = $names[$qualifiedTarget] ?? null;
            $problem = $this->foreignKeyProblem($key, $metadata[$source], $metadata[$target] ?? null, $uniqueKeys[$target] ?? []);
            if ($problem === null) {
                $pairs = array_combine(array_map('strtolower', $key['columns']), array_map('strtolower', $key['foreign_columns']));
                ksort($pairs);
                $signature = json_encode([$source, $target, $pairs]);
                if (isset($seenForeignKeys[$signature])) {
                    continue;
                }
                $seenForeignKeys[$signature] = true;
                foreach ($key['columns'] as $column) {
                    if (isset($claimedColumns[$source][strtolower($column)])) {
                        $problem = 'a source column already participates in another relationship unsupported by the editor';
                        break;
                    }
                }
            }
            if ($problem !== null) {
                $displayTarget = $targetSchema !== $sourceSchema ? $qualifiedTarget : $key['foreign_table'];
                $warnings[] = 'Omitted foreign key '.$source.'('.implode(', ', $key['columns']).') -> '
                    .$displayTarget.'('.implode(', ', $key['foreign_columns']).'): '.$problem.'.';
                continue;
            }
            foreach ($key['columns'] as $column) {
                $claimedColumns[$source][strtolower($column)] = true;
            }
            $definitionsByTable[$source][] = 'FOREIGN KEY ('.implode(', ', array_map($quote, $key['columns'])).') REFERENCES '.$quote($target)
                .' ('.implode(', ', array_map($quote, $key['foreign_columns'])).')';
        }
        $sql = [];
        foreach ($definitionsByTable as $name => $definitions) {
            $sql[] = 'CREATE TABLE '.$quote($name).' ('.implode(', ', $definitions).');';
        }
        if ($sql === []) {
            throw new InvalidArgumentException('No tables were found on this connection.');
        }
        $data = (new SqlDiagramImporter)->parse(implode("\n", $sql), $dialect)['relational'];
        foreach ($data['tables'] as &$table) {
            foreach ($table['columns'] as &$column) {
                $native = $metadata[$table['name']][$column['name']];
                if (isset($native['custom_type'])) {
                    $column['type'] = 'custom';
                    $column['customType'] = $native['custom_type'];
                    unset($column['precision'], $column['scale'], $column['length']);
                }
                $column['autoIncrement'] = (bool) ($native['auto_increment'] ?? false);
                $column['unsigned'] = str_contains(strtolower($native['type']), 'unsigned');
            }
            unset($column);
        }
        unset($table);
        $data['origin'] = ['type' => 'database', 'connection' => $connection, 'importedAt' => now()->toIso8601String()];
        $data['warnings'] = [...$data['warnings'], ...$warnings];
        $data['warnings'][] = 'Schema snapshot: data, defaults, checks, views, triggers, ordinary indexes and ON DELETE/UPDATE actions are not represented. Editing the board does not change the source database.';

        return $data;
    }

    private function foreignKeyProblem(array $key, array $source, ?array $target, array $uniqueKeys): ?string
    {
        if ($target === null) {
            return 'referenced table is missing or outside the imported schema';
        }
        $columns = array_map('strtolower', $key['columns']);
        $targets = array_map('strtolower', $key['foreign_columns']);
        if ($columns === [] || count($columns) !== count($targets)) {
            return 'source and target must have the same nonzero number of columns';
        }
        if (array_diff($columns, array_map('strtolower', array_keys($source))) !== []
            || array_diff($targets, array_map('strtolower', array_keys($target))) !== []) {
            return 'a referenced source or target column is missing';
        }
        sort($targets);
        foreach ($uniqueKeys as $unique) {
            $unique = array_map('strtolower', $unique);
            sort($unique);
            if ($targets === $unique) {
                return null;
            }
        }

        return 'referenced columns are not a complete PRIMARY or UNIQUE key';
    }

    private function read(Closure $query): mixed
    {
        try {
            return $query();
        } catch (\Throwable $exception) {
            throw new RuntimeException('Failed to read connection metadata.', 0, $exception);
        }
    }
}
