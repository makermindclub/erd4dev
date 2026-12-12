<?php

namespace Makermind\Erd4dev\Tests;

use Makermind\Erd4dev\Support\RelationalGraphLayout;
use PHPUnit\Framework\TestCase;

final class RelationalGraphLayoutTest extends TestCase
{
    private function tables(int $count): array
    {
        return array_map(fn ($i) => ['id' => 't'.$i, 'name' => 'table'.$i,
            'columns' => [['name' => 'id', 'key' => 'PK']], 'primaryKey' => ['id']], range(1, $count));
    }

    public function test_topology_counts_distinct_neighbors_and_detects_pivots_and_components(): void
    {
        $tables = $this->tables(5);
        $tables[2]['columns'] = [['name' => 'id', 'key' => 'PK'], ['name' => 'a', 'key' => 'FK'], ['name' => 'b', 'key' => 'FK'], ['name' => 'note']];
        $keys = [['fromTable' => 't3', 'toTable' => 't1', 'fromColumn' => 'a'], ['fromTable' => 't3', 'toTable' => 't2', 'fromColumn' => 'b']];
        $graph = RelationalGraphLayout::analyze($tables, [...$keys, $keys[0], ['fromTable' => 't1', 'toTable' => 't1']]);
        $this->assertCount(2, $graph['neighbors']['t3']);
        $this->assertSame(3, $graph['incidents']['t3']);
        $this->assertSame('pivot', $graph['roles']['t3']);
        $this->assertSame('isolated', $graph['roles']['t4']);
        $this->assertCount(3, $graph['components']);
        $this->assertSame(1, $graph['loops']['t1']);
    }

    public function test_layout_is_deterministic_collision_free_and_visual_only_at_all_scales(): void
    {
        foreach ([1, 2, 15, 50, 100, 200, 500] as $count) {
            $tables = $this->tables($count);
            $keys = [];
            for ($i = 2; $i <= $count; $i++) {
                $keys[] = ['fromTable' => 't'.$i, 'toTable' => 't'.max(1, intdiv($i, 2))];
            }
            $before = serialize([$tables, $keys]);
            $size = fn ($table) => ['width' => 240 + ((int) substr($table['id'], 1) % 3) * 70,
                'height' => 90 + ((int) substr($table['id'], 1) % 5) * 60];
            $start = microtime(true);
            $positions = RelationalGraphLayout::positions($tables, $keys, $size);
            $this->assertLessThan(5, microtime(true) - $start, 'layout budget: '.$count);
            $this->assertCount($count, $positions);
            $this->assertEquals($positions, RelationalGraphLayout::positions(array_reverse($tables), array_reverse($keys), $size));
            $this->assertSame($before, serialize([$tables, $keys]));
            foreach ($tables as $i => $a) {
                foreach (array_slice($tables, $i + 1) as $b) {
                    $pa = $positions[$a['id']]; $pb = $positions[$b['id']];
                    $sa = $size($a); $sb = $size($b);
                    $this->assertTrue($pa['x'] + $sa['width'] <= $pb['x'] || $pb['x'] + $sb['width'] <= $pa['x']
                        || $pa['y'] + $sa['height'] <= $pb['y'] || $pb['y'] + $sb['height'] <= $pa['y'], "overlap: {$a['id']} / {$b['id']}");
                }
            }
        }
    }

    public function test_empty_and_disconnected_models_and_compact_dimensions(): void
    {
        $this->assertSame([], RelationalGraphLayout::positions([], [], fn () => ['width' => 380, 'height' => 100]));
        $tables = $this->tables(8);
        $keys = [['fromTable' => 't1', 'toTable' => 't2'], ['fromTable' => 't3', 'toTable' => 't4']];
        $full = RelationalGraphLayout::positions($tables, $keys, fn () => ['width' => 380, 'height' => 700]);
        $compact = RelationalGraphLayout::positions($tables, $keys, fn () => ['width' => 240, 'height' => 70]);
        $area = fn ($p) => (max(array_column($p, 'x')) + 380) * (max(array_column($p, 'y')) + 700);
        $this->assertLessThan($area($full), $area($compact));
    }
}
