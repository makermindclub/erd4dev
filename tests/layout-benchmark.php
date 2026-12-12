<?php
require __DIR__.'/../vendor/autoload.php';
use Makermind\Erd4dev\Support\BoardLayout;
use Makermind\Erd4dev\Support\RelationalGraphLayout;

$results = [];
foreach ([15, 50, 100, 200, 500] as $count) {
    foreach (['chain', 'star', 'tree', 'cycle', 'communities', 'dense'] as $shape) {
        $tables = $keys = [];
        for ($i = 0; $i < $count; $i++) {
            $tables[] = ['id' => 't'.$i, 'name' => 'table_'.$i, 'columns' => []];
            if (!$i) continue;
            $parent = match ($shape) {
                'star' => 0, 'tree' => intdiv($i - 1, 2),
                'communities' => $i % 10 ? intdiv($i, 10) * 10 : $i - 10,
                default => $i - 1,
            };
            $keys[] = ['fromTable' => 't'.$i, 'toTable' => 't'.$parent];
            if ($shape === 'dense') for ($j = max(0, $i - 6); $j < $i - 1; $j++) $keys[] = ['fromTable' => 't'.$i, 'toTable' => 't'.$j];
        }
        if ($shape === 'cycle') $keys[] = ['fromTable' => 't0', 'toTable' => 't'.($count - 1)];
        $links = array_map(fn ($k) => ['source' => $k['fromTable'], 'target' => $k['toTable']], $keys);
        foreach (['old-full', 'new-full', 'new-compact'] as $strategy) {
            $height = $strategy === 'new-compact' ? 94 : 642;
            $start = hrtime(true);
            if ($strategy === 'old-full') {
                $positions = BoardLayout::centered($tables, $links, fn () => $height, 380, 130, 40);
                if (BoardLayout::hasUndirectedCycle($tables, $links)) $positions = BoardLayout::clearLinkCorridors($tables, $links, $positions, fn () => $height, 380, 40, 36);
                $positions = BoardLayout::alignTerminalNodes($tables, $links, $positions, fn () => $height, 380, 130, fn () => false);
            } else $positions = RelationalGraphLayout::positions($tables, $keys, fn () => ['width' => 380, 'height' => $height]);
            $ms = (hrtime(true) - $start) / 1e6;
            $overlaps = 0; $length = 0;
            foreach ($tables as $i => $a) foreach (array_slice($tables, $i + 1) as $b) {
                $pa = $positions[$a['id']]; $pb = $positions[$b['id']];
                if (abs($pa['x'] - $pb['x']) < 380 && abs($pa['y'] - $pb['y']) < $height) $overlaps++;
            }
            foreach ($keys as $key) {
                $a = $positions[$key['fromTable']]; $b = $positions[$key['toTable']];
                $length += hypot($a['x'] - $b['x'], $a['y'] - $b['y']);
            }
            $results[] = ['tables' => $count, 'shape' => $shape, 'strategy' => $strategy, 'ms' => round($ms, 2), 'overlaps' => $overlaps,
                'area' => round((max(array_column($positions, 'x')) - min(array_column($positions, 'x')) + 380)
                    * (max(array_column($positions, 'y')) - min(array_column($positions, 'y')) + $height)), 'edgeLength' => round($length)];
        }
    }
}
echo json_encode($results, JSON_PRETTY_PRINT)."\n";
