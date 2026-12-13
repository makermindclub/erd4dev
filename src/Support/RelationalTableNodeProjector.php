<?php

namespace Makermind\Erd4dev\Support;

/** Builds relational table nodes with dimensions matching their column rows. */
final class RelationalTableNodeProjector
{
    public const WIDTH = 380;

    private const HEADER_HEIGHT = 62;

    private const BODY_PADDING = 12;

    private const COLUMN_HEIGHT = 44;

    public static function visibleColumns(array $table, string $mode): array
    {
        if ($mode === 'compact') return [];
        if ($mode === 'full') return $table['columns'] ?? [];
        $names = array_unique(array_merge($table['primaryKey'] ?? [], $table['relationshipColumns'] ?? [], ...($table['uniqueKeys'] ?? [])));
        return array_values(array_filter($table['columns'] ?? [], fn ($column) => !empty($column['key']) || in_array($column['name'], $names, true)));
    }

    public static function dimensions(array $table, bool $editable = false, string $mode = 'full'): array
    {
        if ($mode === 'compact') return ['width' => self::WIDTH,
            'height' => max(96, 40 + max(0, (int) ceil((($table['incidentCount'] ?? 0) - 20) / 2) - 1) * 32)];
        return [
            'width' => self::WIDTH,
            'height' => self::HEADER_HEIGHT
                + self::BODY_PADDING
                + ($editable && $mode === 'full' ? 40 : 0)
                + ($mode === 'full' ? 24 * count(array_filter($table['uniqueKeys'] ?? [], fn (array $key): bool => count($key) > 1)) : 0)
                + array_sum(array_map(
                    fn (array $column): int => self::COLUMN_HEIGHT + ($mode === 'full' && ($column['type'] ?? '') === 'enum' ? 34 : 0),
                    self::visibleColumns($table, $mode),
                )),
        ];
    }

    public static function node(array $table, bool $editable = false, string $mode = 'full'): array
    {
        return [
            'id' => $table['id'],
            'position' => ['x' => $table['x'], 'y' => $table['y']],
            'dimensions' => self::dimensions($table, $editable, $mode),
            'data' => [
                'viewMode' => $mode,
                'relatedTables' => $table['relatedTables'] ?? [],
                'relationshipColumns' => $table['relationshipColumns'] ?? [],
                'incidentCount' => $table['incidentCount'] ?? 0,
                'visibleColumns' => self::visibleColumns($table, $mode),
                'foreignKeyCount' => $table['foreignKeyCount'] ?? count(array_filter($table['columns'], fn ($c) => str_contains($c['key'] ?? '', 'FK'))),
                'name' => $table['name'],
                'editable' => $editable,
                'kind' => $table['kind'],
                'columns' => $table['columns'],
                'primaryKey' => $table['primaryKey'],
                'uniqueKeys' => $table['uniqueKeys'] ?? [],
            ],
        ];
    }
}
