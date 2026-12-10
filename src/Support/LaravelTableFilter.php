<?php

namespace Makermind\Erd4dev\Support;

/** Identifies framework-managed tables that should not become Blueprint models. */
final class LaravelTableFilter
{
    private const INTERNAL_TABLES = [
        'cache',
        'cache_locks',
        'erd_diagrams',
        'failed_jobs',
        'job_batches',
        'jobs',
        'migrations',
        'password_reset_tokens',
        'personal_access_tokens',
        'sessions',
    ];

    public function isInternal(string $tableName, string $prefix = ''): bool
    {
        $name = strtolower((string) str($tableName)->afterLast('.'));

        $prefix = strtolower($prefix);
        if ($prefix !== '' && str_starts_with($name, $prefix)) {
            $name = substr($name, strlen($prefix));
        }

        // `users` is intentionally editable and exportable. Developers own
        // aligning that table with their application's authentication setup.
        if ($name === 'users') {
            return false;
        }

        $names = self::INTERNAL_TABLES;
        $configuredDiagramTable = config('erd.table', 'erd_diagrams');
        if (is_string($configuredDiagramTable) && $configuredDiagramTable !== '') {
            $names[] = strtolower((string) str($configuredDiagramTable)->afterLast('.'));
        }

        return in_array($name, $names, true);
    }

    public function tables(array $tables, string $prefix = ''): array
    {
        return array_values(array_filter(
            $tables,
            fn (array $table): bool => ! $this->isInternal((string) ($table['name'] ?? ''), $prefix),
        ));
    }

    public function snapshot(array $data, string $prefix = ''): array
    {
        $originalCount = count($data['tables']);
        $data['tables'] = $this->tables($data['tables'], $prefix);
        if ($data['tables'] === []) {
            throw new \InvalidArgumentException('No application tables were found. Turn off the hide option to import this schema.');
        }

        if (count($data['tables']) !== $originalCount) {
            $includedIds = array_fill_keys(array_column($data['tables'], 'id'), true);
            $data['foreignKeys'] = array_values(array_filter(
                $data['foreignKeys'],
                fn (array $key): bool => isset($includedIds[$key['fromTable']], $includedIds[$key['toTable']]),
            ));
            $data['warnings'][] = 'Laravel internal tables were excluded during import. The users table remains included.';
        }

        return $data;
    }
}
