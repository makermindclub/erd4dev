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
                'data' => $importer->parse($sql, 'sqlite')['relational'] + ['origin' => ['type' => 'performance-fixture']],
            ]);
            $this->line("{$diagram->name}: ".route('erd.boards.relational', $diagram));
        }
        return self::SUCCESS;
    }
}
