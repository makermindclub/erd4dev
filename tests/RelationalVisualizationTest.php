<?php
namespace Makermind\Erd4dev\Tests;

use Makermind\Erd4dev\Support\RelationalTableNodeProjector;
use Makermind\Erd4dev\Support\RelationalForeignKeyEdgeProjector;
use PHPUnit\Framework\TestCase;

final class RelationalVisualizationTest extends TestCase
{
    public function test_modes_change_only_geometry_and_visible_rows(): void
    {
        $table = ['id' => 'a', 'name' => 'A', 'x' => 0, 'y' => 0, 'kind' => 'entity', 'primaryKey' => ['id'], 'uniqueKeys' => [['code']],
            'columns' => [['id' => 'id', 'name' => 'id', 'key' => 'PK'], ['id' => 'code', 'name' => 'code', 'key' => ''], ['id' => 'text', 'name' => 'text', 'key' => '']]];
        $before = serialize($table);
        $compact = RelationalTableNodeProjector::node($table, true, 'compact');
        $keys = RelationalTableNodeProjector::node($table, true, 'keys');
        $full = RelationalTableNodeProjector::node($table, true, 'full');
        $this->assertLessThan($full['dimensions']['height'], $keys['dimensions']['height']);
        $this->assertLessThan($keys['dimensions']['height'], $compact['dimensions']['height']);
        $this->assertSame(['id', 'code'], array_column($keys['data']['visibleColumns'], 'id'));
        $this->assertSame([], $compact['data']['visibleColumns']);
        $this->assertSame($table['columns'], $compact['data']['columns']);
        $this->assertSame($before, serialize($table));
    }

    public function test_edge_keeps_structural_references_arrows_and_cardinalities_in_all_modes(): void
    {
        $tables = [
            ['id' => 'a', 'name' => 'Orders', 'x' => 0, 'y' => 0, 'columns' => [['id' => 'fk', 'name' => 'owner', 'key' => 'FK', 'nullable' => true]]],
            ['id' => 'b', 'name' => 'Users', 'x' => 0, 'y' => 600, 'primaryKey' => ['id'], 'columns' => [['id' => 'pk', 'name' => 'id', 'key' => 'PK']]],
        ];
        $fk = ['id' => 'r', 'fromTable' => 'a', 'toTable' => 'b', 'fromColumn' => 'owner', 'toColumn' => 'id', 'cardinality' => 'N:1'];
        foreach (['compact', 'keys', 'full'] as $mode) {
            $edge = (new RelationalForeignKeyEdgeProjector)->build($tables, [$fk], 380, ['defaultMode' => $mode])[0];
            $this->assertSame('a', $edge['source']); $this->assertSame('b', $edge['target']);
            $this->assertSame('fk', $edge['data']['fromColumnId']);
            $this->assertSame('pk', $edge['data']['toColumnId']);
            $this->assertArrayNotHasKey('markerStart', $edge);
            $this->assertSame('arrowclosed', $edge['markerEnd']);
            $this->assertSame('N:1', $edge['label']);
            $this->assertStringContainsString('Orders.owner', $edge['data']['description']);
            $this->assertStringStartsWith($mode === 'compact' ? 'table-' : 'col-', $edge['sourceHandle']);
        }
    }
    public function test_er_keeps_all_four_crowfoot_cardinalities_on_both_ends(): void
    {
        $projector = new \Makermind\Erd4dev\Support\ErRelationshipEdgeProjector([
            ['id' => 'a', 'name' => 'A'], ['id' => 'b', 'name' => 'B'],
        ]);
        $types = ['cf-one-one', 'cf-zero-one', 'cf-one-many', 'cf-zero-many'];
        foreach ($types as $source) foreach ($types as $target) {
            $edge = $projector->relationEdges(['id' => 'r', 'name' => 'connects', 'from' => 'a', 'to' => 'b',
                'fromAttr' => 'a.id', 'toAttr' => 'b.id', 'childCard' => $source, 'parentCard' => $target, 'attributes' => []])[0];
            $this->assertSame($source, $edge['markerStart']['type']);
            $this->assertSame($target, $edge['markerEnd']['type']);
            $this->assertSame(0, $edge['markerStart']['offset']);
            $this->assertSame(0, $edge['markerEnd']['offset']);
        }
    }

}
