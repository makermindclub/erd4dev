<?php

namespace Makermind\Erd4dev\Commands;

use Illuminate\Console\Command;
use Makermind\Erd4dev\Models\Diagram;
use Makermind\Erd4dev\Support\SqlDiagramImporter;

class SeedPerformanceCommand extends Command
{
    protected $signature = 'erd:seed-performance {--tables=10,20,30,100 : Comma-separated diagram sizes (1-500)} {--columns=12 : Columns per table (2-50)}';

    protected $description = 'Create synthetic delivery-domain diagrams for rendering benchmarks';

    public function handle(SqlDiagramImporter $importer): int
    {
        $sizes = explode(',', $this->option('tables'));
        $columns = filter_var($this->option('columns'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 50]]);
        foreach ($sizes as $size) {
            if (filter_var($size, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]) === false) {
                $this->error('Every table count must be an integer between 1 and 500.');
                return self::FAILURE;
            }
        }
        if ($columns === false) {
            $this->error('Columns must be an integer between 2 and 50.');
            return self::FAILURE;
        }

        $domains = ['customers', 'restaurants', 'orders', 'deliveries', 'couriers', 'payments', 'products', 'addresses', 'reviews', 'promotions'];
        foreach (array_unique(array_map('intval', $sizes)) as $size) {
            $sql = '';
            $previous = null;
            for ($i = 0; $i < $size; $i++) {
                $name = $domains[$i % count($domains)].'_'.($i + 1);
                $fields = ['id INTEGER PRIMARY KEY', $previous ? "parent_id INTEGER REFERENCES {$previous}(id)" : 'reference_id INTEGER'];
                for ($j = 2; $j < $columns; $j++) $fields[] = "field_{$j} VARCHAR(120)";
                $sql .= "CREATE TABLE {$name} (".implode(', ', $fields).");\n";
                $previous = $name;
            }
            $diagram = Diagram::firstOrCreate(['name' => "Performance: {$size} tables", 'type' => Diagram::TYPE_RELATIONAL], [
                'data' => $this->fixture($sql, $importer) + ['origin' => ['type' => 'performance-fixture']],
            ]);
            $this->line("{$diagram->name}: ".route('erd.boards.relational', $diagram));
        }
        return self::SUCCESS;
    }

    private function fixture(string $sql, SqlDiagramImporter $importer): array
    {
        $statements = array_filter(explode(";\n", $sql));
        if (count($statements) <= 250) return $importer->parse($sql, 'sqlite')['relational'];
        // Performance fixtures bypass neither SQL validation nor production limits.
        // Parse bounded batches, then resolve references using the complete table set.
        $model = ['dialect' => 'sqlite', 'tables' => [], 'foreignKeys' => [], 'warnings' => []];
        foreach (array_chunk($statements, 200) as $batchIndex => $batch) {
            if ($batchIndex > 0) $batch[0] = preg_replace('/ REFERENCES [a-z_0-9]+\(id\)/i', '', $batch[0]);
            $part = $importer->parse(implode(";\n", $batch).';', 'sqlite')['relational'];
            $idMap = [];
            foreach ($part['tables'] as $table) {
                $idMap[$table['id']] = 'perf-'.$table['name'];
                foreach ($table['columns'] as $column) $idMap[$column['id']] = 'perf-'.$table['name'].'.'.$column['name'];
            }
            array_walk_recursive($part, function (&$value) use ($idMap) { if (is_string($value) && isset($idMap[$value])) $value = $idMap[$value]; });
            foreach ($part['foreignKeys'] as &$foreignKey) $foreignKey['id'] = 'perf-'.$batchIndex.'-'.$foreignKey['id'];
            unset($foreignKey);
            $model['tables'] = array_merge($model['tables'], $part['tables']);
            $model['foreignKeys'] = array_merge($model['foreignKeys'], $part['foreignKeys']);
        }
        $columns = (int) ceil(sqrt(count($model['tables'])));
        foreach ($model['tables'] as $i => &$table) {
            $table['x'] = ($i % $columns) * 560;
            $table['y'] = intdiv($i, $columns) * 740;
            if (!$i || $i % 200 !== 0) continue;
            $previous = $model['tables'][$i - 1];
            $column = $table['columns'][1];
            $table['columns'][1]['key'] = 'FK';
            $table['columns'][1]['references'] = ['table' => $previous['id'], 'column' => 'id',
                'columnId' => $previous['columns'][0]['id'], 'cardinality' => 'N:1',
                'sourceCard' => 'cf-zero-many', 'targetCard' => 'cf-zero-one', 'relationshipName' => 'perf-boundary-'.$i];
            $model['foreignKeys'][] = ['id' => 'perf-boundary-'.$i, 'fromTable' => $table['id'], 'toTable' => $previous['id'],
                'fromColumn' => $column['name'], 'toColumn' => 'id', 'fromColumnId' => $column['id'],
                'toColumnId' => $previous['columns'][0]['id'], 'cardinality' => 'N:1',
                'sourceCard' => 'cf-zero-many', 'targetCard' => 'cf-zero-one', 'relationshipName' => 'perf-boundary-'.$i];
        }
        unset($table);
        return $model;
    }

}
