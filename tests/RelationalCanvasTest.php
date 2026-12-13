<?php
namespace Makermind\Erd4dev\Tests;

use Makermind\Erd4dev\Support\RelationalCanvas;
use PHPUnit\Framework\TestCase;

final class RelationalCanvasTest extends TestCase
{
    private function model(): array
    {
        return ['tables' => [
            ['id' => 'a', 'name' => 'users', 'x' => 0, 'y' => 0, 'columns' => [['name' => 'id']]],
            ['id' => 'b', 'name' => 'companies', 'x' => 560, 'y' => 0, 'columns' => [['name' => 'private-column-canary']]],
            ['id' => 'c', 'name' => 'franchises', 'x' => 0, 'y' => 300, 'columns' => []],
        ], 'foreignKeys' => [
            ['id' => 'ab', 'fromTable' => 'a', 'toTable' => 'b', 'fromColumn' => 'company_id', 'toColumn' => 'id'],
            ['id' => 'bc', 'fromTable' => 'b', 'toTable' => 'c', 'fromColumn' => 'franchise_id', 'toColumn' => 'id'],
        ]];
    }

    public function test_projection_keeps_boundary_links_but_omits_unloaded_columns(): void
    {
        $model = $this->model();
        $view = RelationalCanvas::project($model, ['a']);
        $this->assertSame(['a'], array_column($view['tables'], 'id'));
        $this->assertSame([], $view['foreignKeys']);
        $this->assertSame([['id' => 'b', 'name' => 'companies', 'relationships' => 1]], $view['boundary']['a']);
        $this->assertStringNotContainsString('private-column-canary', json_encode($view));
        $this->assertCount(3, $model['tables']);
        $expanded = RelationalCanvas::project($model, ['a', 'b']);
        $this->assertCount(1, $expanded['foreignKeys']);
        $this->assertSame('c', $expanded['boundary']['b'][0]['id']);
    }

    public function test_selection_uses_exact_names_and_rejects_unknown_tables(): void
    {
        $data = RelationalCanvas::initialSelection($this->model(), ['users'], 'People');
        $this->assertSame(['a'], $data['visualization']['canvas']['tableIds']);
        $this->assertSame('People', $data['visualization']['canvas']['groups'][0]['name']);
        $this->expectException(\InvalidArgumentException::class);
        RelationalCanvas::initialSelection($this->model(), ['unknown']);
    }
}
