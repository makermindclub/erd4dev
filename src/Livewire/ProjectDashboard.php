<?php

namespace Makermind\Erd4dev\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Makermind\Erd4dev\Models\Diagram;
use Makermind\Erd4dev\Services\RelationalDiagramCreator;
use Makermind\Erd4dev\Services\RelationalDiagramDriftAnalyzer;
use Makermind\Erd4dev\Support\DatabaseDiagramImporter;
use Makermind\Erd4dev\Support\JsonDiagramImporter;
use Makermind\Erd4dev\Support\LaravelTableFilter;
use Makermind\Erd4dev\Support\RelationalCanvas;
use Makermind\Erd4dev\Support\SqlDiagramImporter;

#[Layout('erd::layouts.app')]
class ProjectDashboard extends Component
{
    #[Validate('required|string|max:120')]
    public string $projectName = '';

    #[Validate('required|string|max:120')]
    public string $importProjectName = 'Imported project';

    public bool $showImport = false;

    public string $importJson = '';

    public string $importFormat = 'json';

    public string $importSql = '';

    public string $importConnection = '';
    public string $importDatabase = '';
    #[\Livewire\Attributes\Locked]
    public array $importDatabases = [];
    #[\Livewire\Attributes\Locked]
    public array $importTableCatalog = [];
    public array $importTables = [];
    public string $importTableScope = 'all';
    public string $importGroupName = '';
    #[\Livewire\Attributes\Locked]
    public bool $fileSelectionReady = false;
    #[\Livewire\Attributes\Locked]
    public array $fileTableCatalog = [];
    #[\Livewire\Attributes\Locked]
    public string $fileSelectionHash = '';

    public function backToImportFile(): void
    {
        $this->fileSelectionReady = false; $this->fileTableCatalog = []; $this->fileSelectionHash = '';
        $this->importTables = []; $this->importGroupName = ''; $this->importError = '';
    }

    private function fileHash(string $format): string
    {
        return hash('sha256', $format.'|'.$this->importDialect.'|'.($format === 'sql' ? $this->importSql : $this->importJson));
    }

    public function prepareFileImport(): void
    {
        $this->backToImportFile();
        try {
            $data = $this->importFormat === 'sql'
                ? (new SqlDiagramImporter)->parse($this->importSql, $this->importDialect ?: null)['relational']
                : JsonDiagramImporter::parse($this->importJson);
            if (isset($data['tables']) && $data['tables'] !== []) $this->stageFileTables($data, $this->importFormat);
        } catch (InvalidArgumentException $error) { $this->importError = $error->getMessage(); }
    }

    private function stageFileTables(array $data, string $format): bool
    {
        if ($data['tables'] === []) return true;
        if ($this->fileSelectionReady && hash_equals($this->fileSelectionHash, $this->fileHash($format))) return true;
        $this->fileTableCatalog = array_map(fn ($t) => ['id' => $t['id'], 'name' => $t['name'], 'columns' => count($t['columns'])], $data['tables']);
        $this->importTables = array_column($data['tables'], 'id');
        $this->fileSelectionHash = $this->fileHash($format); $this->fileSelectionReady = true;
        return false;
    }

    private function selectFileTables(array $data): array
    {
        if ($data['tables'] === []) return $data;
        $this->validate(['importGroupName' => 'string|max:60']);
        $ids = RelationalCanvas::validateIds($data['tables'], $this->importTables);
        $name = trim($this->importGroupName);
        if (count($ids) !== count($data['tables']) || $name !== '') {
            $data['visualization']['canvas'] = ['tableIds' => $ids, 'groups' => $name === '' ? [] : [['id' => 'initial', 'name' => $name, 'tableIds' => $ids]]];
        }
        return $data;
    }

    public function updatedImportConnection(): void
    {
        $this->importDatabase = ''; $this->importDatabases = []; $this->updatedImportDatabase();
    }

    public function updatedImportDatabase(): void
    {
        $this->importTableCatalog = []; $this->importTables = []; $this->importTableScope = 'all';
    }

    public function browseImportDatabases(DatabaseDiagramImporter $importer): void
    {
        $this->importError = '';
        try { $this->importDatabases = $importer->databases($this->importConnection); }
        catch (InvalidArgumentException $error) { $this->importError = $error->getMessage(); }
        catch (\Throwable) { $this->importError = 'Could not list databases. Check connection settings and permissions.'; }
    }

    public function browseImportTables(DatabaseDiagramImporter $importer): void
    {
        $this->importError = '';
        try {
            $tables = $importer->catalog($this->importConnection, $this->importDatabase ?: null);
            $filter = new \Makermind\Erd4dev\Support\LaravelTableFilter;
            $prefix = (string) config("database.connections.{$this->importConnection}.prefix", '');
            $this->importTableCatalog = array_values(array_filter($tables, fn ($name) => !$this->hideLaravelTablesOnImport || !$filter->isInternal($name, $prefix)));
            $this->importTables = $this->importTableCatalog; $this->importTableScope = 'selected';
        } catch (InvalidArgumentException $error) { $this->importError = $error->getMessage(); }
        catch (\Throwable) { $this->importError = 'Could not list tables. Check connection settings and permissions.'; }
    }

    public bool $hideLaravelTablesOnImport = true;

    #[Computed]
    public function databaseConnections(): array
    {
        return (new DatabaseDiagramImporter)->connections();
    }

    public string $importDialect = '';

    public string $importError = '';

    public ?int $editingProjectId = null;

    public string $editingProjectName = '';

    #[Computed]
    public function projects(): Collection
    {
        return Diagram::query()
            ->projects()
            ->with('relationalDiagram:id,name,type,source_diagram_id,updated_at,data')
            ->latest('updated_at')
            ->get(['id', 'name', 'type', 'updated_at', 'data']);
    }

    /**
     * IDs of projects whose relational copy no longer matches the ER source.
     *
     * The relational board offers regeneration because it knows which manual
     * edits would be replaced.
     *
     * isOutdated avoids transforming each project merely to build a change list.
     *
     * The legacy computed property form accepts dependency injection.
     *
     * @return array<int, int>
     */
    public function getOutdatedRelationalProperty(RelationalDiagramDriftAnalyzer $drift): array
    {
        return $this->projects
            ->filter(fn (Diagram $project): bool => $project->relationalDiagram !== null
                && $drift->isOutdated($project->data ?? [], $project->relationalDiagram->data ?? []))
            ->pluck('id')
            ->all();
    }

    public function createProject(): void
    {
        $this->validateOnly('projectName');

        $diagram = Diagram::create([
            'name' => trim($this->projectName),
            'type' => Diagram::TYPE_ENTITY_RELATIONSHIP,
            'data' => [],
        ]);

        $this->redirectRoute('erd.boards.er', $diagram, navigate: true);
    }

    public function toggleImport(string $format = 'json'): void
    {
        if ($format === 'database' && config('erd.ad_hoc_import')) {
            $this->redirectRoute('erd.import.database');

            return;
        }
        if ($format === 'database') {
            $connections = $this->databaseConnections;
            $default = config('database.default');
            $this->importConnection = array_key_exists($default, $connections) ? $default : (array_key_first($connections) ?? '');
        }
        $this->backToImportFile();
        $this->showImport = ! $this->showImport || $this->importFormat !== $format;
        $this->importFormat = in_array($format, ['sql', 'database'], true) ? $format : 'json';
        $this->importError = '';
        $this->resetValidation('importProjectName');
    }

    #[Computed]
    public function detectedSqlDialect(): ?string
    {
        return SqlDiagramImporter::detectDialect($this->importSql);
    }

    public function importSqlProject(SqlDiagramImporter $importer): void
    {
        $this->validateOnly('importProjectName');
        $this->importError = '';

        try {
            $data = $importer->parse($this->importSql, $this->importDialect ?: null);
            if (!$this->stageFileTables($data['relational'], 'sql')) return;
            $data['relational'] = $this->selectFileTables($data['relational']);
        } catch (InvalidArgumentException $exception) {
            $this->importError = $exception->getMessage();

            return;
        }

        $diagram = Diagram::create([
            'name' => trim($this->importProjectName),
            'type' => Diagram::TYPE_RELATIONAL,
            'data' => $data['relational'] + ['origin' => ['type' => 'sql', 'importedAt' => now()->toIso8601String()]],
        ]);

        // The imported canvas starts with a fresh Alpine/Livewire document.
        $this->redirectRoute('erd.boards.relational', $diagram);
    }

    public function importDatabaseProject(DatabaseDiagramImporter $importer): void
    {
        if (config('erd.ad_hoc_import')) {
            $this->importError = 'Use a one-time connection in standalone mode.';

            return;
        }
        $this->validateOnly('importProjectName');
        $this->importError = '';
        try {
            $this->validate(['importTableScope' => 'in:all,selected', 'importTables' => 'array|max:250', 'importTables.*' => 'string|max:512', 'importGroupName' => 'string|max:60']);
            $data = $importer->import($this->importConnection, $this->importDatabase ?: null);
            if ($this->hideLaravelTablesOnImport) {
                $prefix = (string) config("database.connections.{$this->importConnection}.prefix", '');
                $data = (new LaravelTableFilter)->snapshot($data, $prefix);
            }
            if ($this->importTableScope === 'selected') $data = RelationalCanvas::initialSelection($data, $this->importTables, $this->importGroupName);
        } catch (InvalidArgumentException $exception) {
            $this->importError = $exception->getMessage();

            return;
        } catch (\Throwable $exception) {
            // Connection exceptions may contain DSNs or credentials.
            $this->importError = 'Could not read the schema. Check the connection settings and metadata read permissions.';

            return;
        }

        $diagram = Diagram::create([
            'name' => trim($this->importProjectName),
            'type' => Diagram::TYPE_RELATIONAL,
            'data' => $data,
        ]);
        // The imported canvas starts with a fresh Alpine/Livewire document.
        $this->redirectRoute('erd.boards.relational', $diagram);
    }

    public function importProject(): void
    {
        $this->validateOnly('importProjectName');

        $this->importError = '';

        try {
            $data = JsonDiagramImporter::parse($this->importJson);
            if (array_key_exists('tables', $data)) {
                if (!$this->stageFileTables($data, 'json')) return;
                $data = $this->selectFileTables($data);
            }
        } catch (InvalidArgumentException $exception) {
            $this->importError = $exception->getMessage();

            return;
        }

        $relational = array_key_exists('tables', $data);
        $diagram = Diagram::create([
            'name' => trim($this->importProjectName),
            'type' => $relational ? Diagram::TYPE_RELATIONAL : Diagram::TYPE_ENTITY_RELATIONSHIP,
            'data' => $data,
        ]);

        $this->redirectRoute($relational ? 'erd.boards.relational' : 'erd.boards.er', $diagram);
    }

    public function createRelational(int $sourceDiagramId, RelationalDiagramCreator $copy): void
    {
        $source = Diagram::query()
            ->whereKey($sourceDiagramId)
            ->where('type', Diagram::TYPE_ENTITY_RELATIONSHIP)
            ->firstOrFail();

        $this->redirectRoute('erd.boards.relational', $copy->findOrCreate($source), navigate: true);
    }

    public function startRename(int $projectId): void
    {
        $project = Diagram::query()
            ->whereKey($projectId)
            ->projects()
            ->firstOrFail();

        $this->editingProjectId = $project->id;
        $this->editingProjectName = $project->name;
        $this->resetValidation('editingProjectName');
    }

    public function cancelRename(): void
    {
        $this->editingProjectId = null;
        $this->editingProjectName = '';
        $this->resetValidation('editingProjectName');
    }

    public function renameProject(): void
    {
        if ($this->editingProjectId === null) {
            return;
        }

        $this->editingProjectName = trim($this->editingProjectName);
        $this->validate(['editingProjectName' => 'required|string|max:120']);

        $project = Diagram::query()
            ->whereKey($this->editingProjectId)
            ->projects()
            ->with('relationalDiagram')
            ->firstOrFail();

        DB::transaction(function () use ($project): void {
            $oldName = $project->name;
            $project->update(['name' => $this->editingProjectName]);

            if (in_array($project->relationalDiagram?->name, [$oldName.' — Relational', $oldName.' — Relacional'], true)) {
                $project->relationalDiagram->update(['name' => $this->editingProjectName.' — Relational']);
            }
        });

        $this->cancelRename();
        unset($this->projects);
    }

    public function deleteProject(int $projectId): void
    {
        Diagram::query()
            ->whereKey($projectId)
            ->projects()
            ->firstOrFail()
            ->delete();
    }

    public function render(): View
    {
        return view('erd::livewire.project-dashboard');
    }
}
