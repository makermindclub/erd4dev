<?php

namespace Makermind\Erd4dev\Support;

/** Builds the WireFlow edge payload from the saved relational model. */
final class RelationalForeignKeyEdgeProjector
{
    private const RECURSIVE_SIDES = ['right', 'left'];

    public function build(array $tables, array $foreignKeys, int $tableWidth, ?array $view = null): array
    {
        $recursiveSlots = [];
        $tablePositions = collect($tables)->mapWithKeys(fn (array $table) => [
            $table['id'] => ['x' => $table['x'], 'y' => $table['y']],
        ])->all();

        $pairTotals = [];
        foreach ($foreignKeys as $foreignKey) {
            if ($foreignKey['fromTable'] === $foreignKey['toTable']) {
                continue;
            }
            $pairKey = $foreignKey['fromTable'].'::'.$foreignKey['toTable'];
            $pairTotals[$pairKey] = ($pairTotals[$pairKey] ?? 0) + 1;
        }

        $edges = [];
        $usedIds = [];
        foreach ($foreignKeys as $foreignKey) {
            $edge = $this->edgeFor(
                $foreignKey, $tables, $tablePositions, $pairTotals, $tableWidth, $recursiveSlots,
            );
            // Older diagrams can contain repeated FK IDs. Each rendered edge
            // needs its own SVG path, even when the stored IDs collide.
            $baseId = $edge['id'];
            $suffix = 2;
            while (isset($usedIds[$edge['id']])) {
                $edge['id'] = $baseId.'-'.$suffix++;
            }
            $usedIds[$edge['id']] = true;
            $edge = $this->decorate($edge, $foreignKey, $tables, $view);
            $edges[] = $edge;
        }

        $constraints = [];
        foreach ($edges as $edge) {
            $name = $edge['data']['relationshipName'];
            if ($name !== '') $constraints[$edge['source'].'|'.$edge['target'].'|'.$name][] = $edge['data']['description'];
        }
        foreach ($edges as &$edge) {
            $name = $edge['data']['relationshipName'];
            if ($name !== '') $edge['data']['description'] = implode("\n", $constraints[$edge['source'].'|'.$edge['target'].'|'.$name]);
        }
        unset($edge);
        return $edges;
    }

    private function decorate(array $edge, array $key, array $tables, ?array $view): array
    {
        $byId = array_column($tables, null, 'id');
        $from = $byId[$key['fromTable']] ?? [];
        $to = $byId[$key['toTable']] ?? [];
        $fromId = $this->columnIdForForeignKey($tables, $key, 'from');
        $toId = $this->columnIdForForeignKey($tables, $key, 'to');
        $column = collect($from['columns'] ?? [])->first(fn ($c) => ($c['id'] ?? null) === $fromId);
        $nullable = (bool) ($column['nullable'] ?? false);
        $one = in_array(explode(':', $key['cardinality'] ?? 'N:1')[0], ['1', '0..1'], true);
        $allowed = ['cf-one-one', 'cf-zero-one', 'cf-one-many', 'cf-zero-many'];
        $sourceCard = in_array($key['sourceCard'] ?? '', $allowed, true) ? $key['sourceCard'] : ($one ? 'cf-zero-one' : 'cf-zero-many');
        $targetCard = in_array($key['targetCard'] ?? '', $allowed, true) ? $key['targetCard'] : ($nullable ? 'cf-zero-one' : 'cf-one-one');
        $edge['markerEnd'] = 'arrowclosed';
        $name = trim((string) ($key['relationshipName'] ?? ''));
        if ($name !== '' && !str_starts_with($edge['label'], $name.' · ')) $edge['label'] = $name.' · '.$edge['label'];
        $edge['data'] = [
            'cardinalityLabel' => $key['cardinality'] ?? 'N:1',
            'displayCardinality' => ($from['x'] ?? 0) > ($to['x'] ?? 0) && $key['fromTable'] !== $key['toTable']
                ? implode(':', array_reverse(explode(':', $key['cardinality'] ?? 'N:1'))) : ($key['cardinality'] ?? 'N:1'), 'sourceCard' => $sourceCard, 'targetCard' => $targetCard,
            'foreignKeyId' => $key['id'], 'fromTable' => $key['fromTable'], 'toTable' => $key['toTable'],
            'fromColumnId' => $fromId, 'toColumnId' => $toId,
            'fromColumn' => $key['fromColumn'], 'toColumn' => $key['toColumn'],
            'relationshipName' => $key['relationshipName'] ?? '',
            'cardinality' => $key['cardinality'] ?? 'N:1', 'optional' => $targetCard === 'cf-zero-one',
            'description' => ($key['relationshipName'] ?? $key['id']).': '.($from['name'] ?? $key['fromTable']).'.'.$key['fromColumn']
                .' → '.($to['name'] ?? $key['toTable']).'.'.$key['toColumn']
                .' · '.(in_array($key['toColumn'], $to['primaryKey'] ?? [], true) ? 'PK' : 'UNIQUE')
                .' · '.($key['cardinality'] ?? 'N:1').' · '.($nullable ? 'optional reference' : 'required reference'),
        ];
        if ($view !== null) {
            $edge['label'] = $edge['data']['displayCardinality'];
            if (!empty($view['showColumnNamesOnEdges'])) $edge['label'] .= ' · '.$key['fromColumn'].' → '.$key['toColumn'];
            foreach (['source' => [$from, $fromId], 'target' => [$to, $toId]] as $end => [$table, $columnId]) {
                $mode = RelationalViewState::mode($view, $table['id'] ?? '');
                $visible = array_column(RelationalTableNodeProjector::visibleColumns($table, $mode), 'id');
                $handle = $edge[$end.'Handle'] ?? 'table-right';
                $side = substr($handle, strrpos($handle, '-') + 1);
                $edge[$end.'Handle'] = $columnId !== null && in_array($columnId, $visible, true)
                    ? 'col-'.$columnId.'-'.$side : 'table-'.$side;
            }
            // Compact endpoints can use vertical borders. Column endpoints retain
            // row handles; the browser refines side costs using measured obstacles.
            if ($key['fromTable'] !== $key['toTable'] && str_starts_with($edge['sourceHandle'], 'table-')
                && str_starts_with($edge['targetHandle'], 'table-') && abs(($to['x'] ?? 0) - ($from['x'] ?? 0)) < 380) {
                $down = ($to['y'] ?? 0) > ($from['y'] ?? 0);
                $edge['sourceHandle'] = 'table-'.($down ? 'bottom' : 'top');
                $edge['targetHandle'] = 'table-'.($down ? 'top' : 'bottom');
            }
        }
        return $edge;
    }

    private function edgeFor(
        array $foreignKey,
        array $tables,
        array $tablePositions,
        array $pairTotals,
        int $tableWidth,
        array &$recursiveSlots,
    ): array {
        $isRecursive = $foreignKey['fromTable'] === $foreignKey['toTable'];
        $cardinality = $foreignKey['cardinality'] ?? 'N:1';
        $relationshipName = trim((string) ($foreignKey['relationshipName'] ?? ''));
        $pairKey = $foreignKey['fromTable'].'::'.$foreignKey['toTable'];
        $isParallel = ! $isRecursive && ($pairTotals[$pairKey] ?? 0) > 1;
        $from = $tablePositions[$foreignKey['fromTable']] ?? ['x' => 0, 'y' => 0];
        $to = $tablePositions[$foreignKey['toTable']] ?? ['x' => 0, 'y' => 0];
        // Read the label left to right while keeping the FK as the arrow source.
        $displayCardinality = ! $isRecursive && $from['x'] > $to['x']
            ? implode(':', array_reverse(explode(':', $cardinality)))
            : $cardinality;

        $edge = [
            'id' => $foreignKey['id'],
            'source' => $foreignKey['fromTable'],
            'target' => $foreignKey['toTable'],
            'label' => match (true) {
                $isRecursive && $relationshipName !== '' => $relationshipName.' · '.$displayCardinality,
                $isParallel => $foreignKey['fromColumn'].' · '.$displayCardinality,
                default => $displayCardinality,
            },
            'color' => '#38bdf8',
            'strokeWidth' => 1.6,
            'markerEnd' => 'arrowclosed',
        ];

        // Every edge starts at an FK row and ends at its referenced row.
        $fromColumnId = $this->columnIdForForeignKey($tables, $foreignKey, 'from');
        $toColumnId = $this->columnIdForForeignKey($tables, $foreignKey, 'to');

        if ($fromColumnId === null || $toColumnId === null) {
            return array_merge($edge, ['type' => 'floating', 'pathType' => 'smoothstep', 'class' => 'relational-cardinality']);
        }

        if ($isRecursive) {
            return $this->recursiveEdge($edge, $foreignKey, $fromColumnId, $toColumnId, $recursiveSlots);
        }

        return $this->ordinaryEdge($edge, $fromColumnId, $toColumnId, $from, $to, $isParallel, $tableWidth);
    }

    private function recursiveEdge(array $edge, array $foreignKey, string $fromColumnId, string $toColumnId, array &$slots): array
    {
        $slot = $slots[$foreignKey['fromTable']] ?? 0;
        $slots[$foreignKey['fromTable']] = $slot + 1;
        $side = self::RECURSIVE_SIDES[$slot % count(self::RECURSIVE_SIDES)];

        return array_merge($edge, [
            'type' => 'relational-self-loop',
            'pathType' => 'smoothstep',
            'sourceHandle' => 'col-'.$fromColumnId.'-'.$side,
            'targetHandle' => 'col-'.$toColumnId.'-'.$side,
            'class' => 'relational-cardinality relational-self-reference',
        ]);
    }

    private function ordinaryEdge(array $edge, string $fromColumnId, string $toColumnId, array $from, array $to, bool $isParallel, int $tableWidth): array
    {
        $side = $to['x'] >= $from['x'] ? 'right' : 'left';
        $tablesOverlapHorizontally = abs($to['x'] - $from['x']) < $tableWidth;
        $opposite = $tablesOverlapHorizontally
            ? $side
            : ($side === 'right' ? 'left' : 'right');

        return array_merge($edge, [
            'type' => 'smoothstep',
            'pathType' => 'smoothstep',
            'sourceHandle' => 'col-'.$fromColumnId.'-'.$side,
            'targetHandle' => 'col-'.$toColumnId.'-'.$opposite,
            'class' => 'relational-cardinality'.($isParallel ? ' relational-parallel-reference' : ''),
        ]);
    }

    private function columnIdForForeignKey(array $tables, array $foreignKey, string $end): ?string
    {
        $tableId = $foreignKey[$end.'Table'];
        $stableId = $foreignKey[$end.'ColumnId'] ?? null;
        $columnName = $foreignKey[$end.'Column'];
        $tableIndex = array_search($tableId, array_column($tables, 'id'), true);

        if ($tableIndex === false) {
            return null;
        }

        foreach ($tables[$tableIndex]['columns'] as $column) {
            if (($stableId !== null && $column['id'] === $stableId) || $column['name'] === $columnName) {
                return $column['id'];
            }
        }

        return null;
    }
}
