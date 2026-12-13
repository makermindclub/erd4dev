<?php

namespace Makermind\Erd4dev\Support;

/** Deterministic, visual-only topology analysis and bounded community layout. */
final class RelationalGraphLayout
{
    public static function analyze(array $tables, array $keys): array
    {
        $nodes = [];
        foreach ($tables as $table) {
            if (isset($table['id'])) $nodes[(string) $table['id']] = $table;
        }
        ksort($nodes, SORT_STRING);
        $neighbors = $outgoing = $incoming = $incidents = $loops = $foreignColumns = [];
        foreach ($nodes as $id => $table) {
            $neighbors[$id] = $foreignColumns[$id] = [];
            $outgoing[$id] = $incoming[$id] = $incidents[$id] = $loops[$id] = 0;
        }
        $targets = $neighbors;
        foreach ($keys as $key) {
            $a = $key['fromTable'] ?? ''; $b = $key['toTable'] ?? '';
            if (!isset($nodes[$a], $nodes[$b])) continue;
            $outgoing[$a]++; $incoming[$b]++;
            if ($a === $b) { $loops[$a]++; continue; }
            $incidents[$a]++; $incidents[$b]++;
            $neighbors[$a][$b] = $b; $neighbors[$b][$a] = $a;
            $targets[$a][$b] = true;
            if (isset($key['fromColumn'])) $foreignColumns[$a][$key['fromColumn']] = true;
        }
        $roles = $scores = [];
        foreach ($nodes as $id => $table) {
            ksort($neighbors[$id], SORT_STRING);
            $neighbors[$id] = array_values($neighbors[$id]);
            $degree = count($neighbors[$id]);
            $fkNames = array_keys($foreignColumns[$id]);
            $primary = $table['primaryKey'] ?? [];
            $composite = count($primary) >= 2 && count(array_diff($primary, $fkNames)) === 0;
            foreach ($table['uniqueKeys'] ?? [] as $unique) {
                $composite = $composite || (count($unique) >= 2 && count(array_diff($unique, $fkNames)) === 0);
            }
            $pivot = count($targets[$id]) >= 2 && ($composite || ($table['kind'] ?? '') === 'associative'
                || (count($fkNames) >= 2 && count($fkNames) / max(1, count($table['columns'] ?? [])) >= 0.5));
            $roles[$id] = match (true) {
                $degree === 0 => 'isolated', $pivot => 'pivot', $degree === 1 => 'peripheral',
                $degree >= 3 => 'hub', default => 'intermediate',
            };
            // Distinct connectivity is deliberately independent of parallel FK count.
            $scores[$id] = $degree + array_sum(array_map(fn ($n) => count($neighbors[$n]), $neighbors[$id])) / max(1, count($nodes));
        }
        $components = []; $seen = [];
        foreach (array_keys($nodes) as $id) {
            if (isset($seen[$id])) continue;
            $queue = [$id]; $seen[$id] = true;
            for ($i = 0; $i < count($queue); $i++) {
                foreach ($neighbors[$queue[$i]] as $next) {
                    if (isset($seen[$next])) continue;
                    $seen[$next] = true; $queue[] = $next;
                }
            }
            $components[] = $queue;
        }
        return compact('nodes', 'neighbors', 'outgoing', 'incoming', 'incidents', 'loops', 'roles', 'scores', 'components');
    }

    public static function positions(array $tables, array $keys, callable $dimensions): array
    {
        $graph = self::analyze($tables, $keys);
        if (!$graph['nodes']) return [];
        $sizes = [];
        foreach ($graph['nodes'] as $id => $table) {
            $size = $dimensions($table);
            $sizes[$id] = ['width' => max(1, $size['width']), 'height' => max(1, $size['height'])];
        }
        $groups = [];
        foreach ($graph['components'] as $component) {
            foreach (self::communities($component, $graph) as $members) {
                $groups[] = self::placeCommunity($members, $graph, $sizes);
            }
        }
        // Pack real community boxes in shelves; adjacent communities are visited
        // in graph order, disconnected components follow as independent boxes.
        $area = array_sum(array_map(fn ($g) => ($g['width'] + 100) * ($g['height'] + 100), $groups));
        $limit = max(max(array_column($groups, 'width')), sqrt($area) * 1.25);
        $x = $y = 0; $rowHeight = 0; $positions = [];
        foreach ($groups as $group) {
            if ($x > 0 && $x + $group['width'] > $limit) { $x = 0; $y += $rowHeight + 120; $rowHeight = 0; }
            foreach ($group['positions'] as $id => $point) {
                $positions[$id] = ['x' => (int) round($point['x'] + $x), 'y' => (int) round($point['y'] + $y)];
            }
            $x += $group['width'] + 120;
            $rowHeight = max($rowHeight, $group['height']);
        }
        return $positions;
    }

    private static function communities(array $component, array $graph): array
    {
        $rank = fn ($a, $b) => [-$graph['scores'][$a], $graph['nodes'][$a]['name'] ?? '', $a]
            <=> [-$graph['scores'][$b], $graph['nodes'][$b]['name'] ?? '', $b];
        usort($component, $rank);
        $density = array_sum(array_map(fn ($id) => count($graph['neighbors'][$id]), $component)) / max(1, count($component) * (count($component) - 1));
        $capacity = $density > 0.35 ? 12 : 24;
        if (count($component) <= 15 && $density < 0.5) return [$component];
        $remaining = array_fill_keys($component, true); $groups = [];
        foreach ($component as $seed) {
            if (!isset($remaining[$seed])) continue;
            $group = []; $queue = [$seed]; $queued = [$seed => true];
            for ($i = 0; $i < count($queue) && count($group) < $capacity; $i++) {
                $id = $queue[$i];
                if (!isset($remaining[$id])) continue;
                unset($remaining[$id]); $group[] = $id;
                $next = $graph['neighbors'][$id]; usort($next, $rank);
                foreach ($next as $n) {
                    if (isset($remaining[$n]) && !isset($queued[$n])) { $queued[$n] = true; $queue[] = $n; }
                }
            }
            $groups[] = $group;
        }
        // Deterministic greedy ordering by inter-community edge weight.
        $ordered = [array_shift($groups)];
        while ($groups) {
            $placed = array_fill_keys(array_merge(...$ordered), true);
            $best = 0; $weight = -1;
            foreach ($groups as $i => $group) {
                $score = 0;
                foreach ($group as $id) foreach ($graph['neighbors'][$id] as $n) $score += isset($placed[$n]) ? 1 : 0;
                if ($score > $weight) { $weight = $score; $best = $i; }
            }
            $ordered[] = $groups[$best]; unset($groups[$best]); $groups = array_values($groups);
        }
        return $ordered;
    }

    private static function placeCommunity(array $members, array $graph, array $sizes): array
    {
        $hub = $members[0];
        $width = max(array_map(fn ($id) => $sizes[$id]['width'], $members));
        $height = max(array_map(fn ($id) => $sizes[$id]['height'], $members));
        $traffic = max(array_map(fn ($id) => $graph['incidents'][$id] + 2 * $graph['loops'][$id], $members));
        $gap = 144 + min(96, $traffic * 8);
        $stepX = $width + $gap; $stepY = $height + $gap;
        $cells = [$hub => [0, 0]]; $occupied = ['0:0' => true];
        $pending = array_values(array_diff($members, [$hub]));
        while ($pending) {
            usort($pending, function ($a, $b) use ($graph, $cells) {
                $links = fn ($id) => count(array_intersect($graph['neighbors'][$id], array_keys($cells)));
                return [-$links($a), $graph['roles'][$a] === 'pivot' ? 1 : 0, -$graph['scores'][$a], $a]
                    <=> [-$links($b), $graph['roles'][$b] === 'pivot' ? 1 : 0, -$graph['scores'][$b], $b];
            });
            $id = array_shift($pending); $best = null; $cost = INF;
            $radius = (int) ceil(sqrt(count($members))) + 1;
            for ($cx = -$radius; $cx <= $radius; $cx++) for ($cy = -$radius; $cy <= $radius; $cy++) {
                if (isset($occupied[$cx.':'.$cy])) continue;
                $candidate = [$cx, $cy];
                $score = self::cellCost($id, $candidate, $cells, $graph, $stepX, $stepY);
                if ($score < $cost) { $best = $candidate; $cost = $score; }
            }
            $cells[$id] = $best; $occupied[$best[0].':'.$best[1]] = true;
        }
        // Two bounded swap passes shorten links without changing the collision-free cells.
        for ($pass = 0; $pass < 2; $pass++) {
            foreach ($members as $i => $a) foreach (array_slice($members, $i + 1) as $b) {
                if ($a === $hub || $b === $hub) continue;
                $old = self::cellCost($a, $cells[$a], $cells, $graph, $stepX, $stepY)
                    + self::cellCost($b, $cells[$b], $cells, $graph, $stepX, $stepY);
                $new = self::cellCost($a, $cells[$b], $cells, $graph, $stepX, $stepY)
                    + self::cellCost($b, $cells[$a], $cells, $graph, $stepX, $stepY);
                if ($new + 0.01 < $old) [$cells[$a], $cells[$b]] = [$cells[$b], $cells[$a]];
            }
        }
        $minX = min(array_column($cells, 0)); $minY = min(array_column($cells, 1));
        $positions = [];
        foreach ($cells as $id => [$cx, $cy]) {
            $positions[$id] = ['x' => ($cx - $minX) * $stepX + ($width - $sizes[$id]['width']) / 2,
                'y' => ($cy - $minY) * $stepY + ($height - $sizes[$id]['height']) / 2];
        }
        return ['positions' => $positions, 'width' => (max(array_column($cells, 0)) - $minX) * $stepX + $width,
            'height' => (max(array_column($cells, 1)) - $minY) * $stepY + $height];
    }

    private static function cellCost(string $id, array $point, array $cells, array $graph, float $sx, float $sy): float
    {
        $score = hypot($point[0] * $sx, $point[1] * $sy) * 0.18;
        $linked = [];
        foreach ($graph['neighbors'][$id] as $n) {
            if (!isset($cells[$n])) continue;
            $linked[] = $cells[$n];
            $dx = abs($point[0] - $cells[$n][0]); $dy = abs($point[1] - $cells[$n][1]);
            $score += hypot($dx * $sx, $dy * $sy) + ($dx === 0 ? 120 : 0);
        }
        if ($graph['roles'][$id] === 'pivot' && count($linked) > 1) {
            $score += hypot(($point[0] - array_sum(array_column($linked, 0)) / count($linked)) * $sx,
                ($point[1] - array_sum(array_column($linked, 1)) / count($linked)) * $sy) * 1.8;
        }
        $active = $cells;
        unset($active[$id]);
        $active[] = $point;
        $spanX = (max(array_column($active, 0)) - min(array_column($active, 0)) + 1) * $sx;
        $spanY = (max(array_column($active, 1)) - min(array_column($active, 1)) + 1) * $sy;
        // Penalize long strips and area expansion, while keeping graph proximity
        // as the primary soft cost. This avoids chains collapsing into tall towers.
        $score += 0.3 * ($spanX + $spanY) + 1.5 * max(0, $spanY - $spanX * 1.35, $spanX - $spanY * 1.8);
        return $score;
    }
}
