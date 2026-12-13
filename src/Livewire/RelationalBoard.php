<?php

namespace Makermind\Erd4dev\Livewire;

use ArtisanFlow\WireFlow\Concerns\WithWireFlow;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Makermind\Erd4dev\Support\LaravelTableFilter;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Makermind\Erd4dev\Livewire\Concerns\HandlesDiagramJsonExport;
use Makermind\Erd4dev\Models\Diagram;
use Makermind\Erd4dev\Services\BlueprintDraftGenerator;
use Makermind\Erd4dev\Services\BlueprintDraftWriter;
use Makermind\Erd4dev\Services\GuidedRelationshipBuilder;
use Makermind\Erd4dev\Services\ErToRelationalTransformer;
use Makermind\Erd4dev\Services\RelationalColumnUpdater;
use Makermind\Erd4dev\Services\RelationalDiagramDriftAnalyzer;
use Makermind\Erd4dev\Services\RelationalSqlGenerator;
use Makermind\Erd4dev\Services\RelationalStructureEditor;
use Makermind\Erd4dev\Support\RelationalGraphLayout;
use Makermind\Erd4dev\Support\RelationalCanvas;
use Makermind\Erd4dev\Support\RelationalViewState;
use Makermind\Erd4dev\Support\DataTypeCatalog;
use Makermind\Erd4dev\Support\RelationalForeignKeyEdgeProjector;
use Makermind\Erd4dev\Support\RelationalTableNodeProjector;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Layout('erd::layouts.app')]
class RelationalBoard extends Component
{
    use HandlesDiagramJsonExport;
    use WithWireFlow;

    #[Locked]
    public string $dialect = 'mysql';

    #[Locked]
    public int $diagramId;

    #[Locked]
    public ?int $sourceDiagramId = null;

    #[Locked]
    public string $diagramName;

    #[Locked]
    public string $sourceDiagramName;

    #[Locked]
    public array $tables = [];

    #[Locked]
    public array $foreignKeys = [];

    #[Locked]
    public array $warnings = [];

    #[Locked]
    public bool $isCustomized = false;

    /**
     * Fingerprint of the ER model at the last generation.
     *
     * Drift detection depends on the source ER, not manually edited tables.
     */
    #[Locked]
    public ?string $sourceFingerprint = null;

    #[Locked]
    public array $tableView = [];

    #[Locked]
    public ?array $canvasTableIds = null;

    #[Locked]
    public array $tableCatalog = [];

    #[Locked]
    public array $tableGroups = [];

    public bool $showTablePicker = false;
    public array $canvasDraft = [];
    public string $newTableGroupName = '';

    private bool $canvasPayloadReduced = false;
    private array $completeTables = [];
    private array $completeKeys = [];

    public bool $showSql = false;

    #[Locked]
    public ?string $databaseImportConnection = null;

    #[Locked]
    public bool $hideLaravelTables = false;

    #[Locked]
    public string $sqlPreview = '';

    #[Locked]
    public ?string $sqlError = null;

    public function mount(Diagram $diagram, ErToRelationalTransformer $transformer): void
    {
        abort_unless($diagram->type === Diagram::TYPE_RELATIONAL, 404);

        $source = $diagram->source_diagram_id ? $diagram->sourceDiagram()->firstOrFail() : null;
        abort_if($source && $source->type !== Diagram::TYPE_ENTITY_RELATIONSHIP, 404);

        $this->diagramId = $diagram->id;
        $this->sourceDiagramId = $source?->id;
        $this->diagramName = $diagram->name;
        $this->sourceDiagramName = $source?->name ?? $diagram->name;

        $data = $diagram->data;
        if ($source && ! isset($data['tables'], $data['foreignKeys'])) {
            $data = $transformer->transform($source->data ?? []);
            $diagram->update(['data' => $data]);
        }

        $this->sourceFingerprint = $data['sourceFingerprint'] ?? null;
        if (($data['origin']['type'] ?? null) === 'database') {
            $this->databaseImportConnection = $data['origin']['connection'] ?? null;
        }
        $this->fillFromData($data);
    }

    public function hydrate(): void
    {
        // Only selected tables cross the wire. Restore the authoritative complete
        // snapshot on the server before any structural action or export.
        $this->fillFromData($this->savedDiagram()->data ?? []);
    }

    public function dehydrate(): void
    {
        $this->reduceCanvasPayload();
    }

    private function savedDiagram(): Diagram
    {
        return Diagram::query()->whereKey($this->diagramId)->where('type', Diagram::TYPE_RELATIONAL)
            ->where('source_diagram_id', $this->sourceDiagramId)->firstOrFail();
    }

    private function graphTables(): array
    {
        return $this->canvasPayloadReduced ? $this->completeTables : $this->tables;
    }

    private function graphKeys(): array
    {
        return $this->canvasPayloadReduced ? $this->completeKeys : $this->foreignKeys;
    }

    private function canvasProjection(): array
    {
        return RelationalCanvas::project(['tables' => $this->graphTables(), 'foreignKeys' => $this->graphKeys()], $this->canvasTableIds);
    }

    private function reduceCanvasPayload(): void
    {
        if ($this->canvasPayloadReduced) return;
        $view = $this->canvasProjection();
        $this->completeTables = $this->tables; $this->completeKeys = $this->foreignKeys;
        $this->tables = $view['tables']; $this->foreignKeys = $view['foreignKeys'];
        $this->tableCatalog = $view['catalog']; $this->canvasPayloadReduced = true;
    }

    public function openTablePicker(): void
    {
        $this->canvasDraft = array_column($this->canvasProjection()['tables'], 'id');
        $this->showTablePicker = true;
    }

    public function applyCanvasSelection(): void
    {
        try { $ids = RelationalCanvas::validateIds($this->tables, $this->canvasDraft); }
        catch (InvalidArgumentException $error) { $this->addError('canvasDraft', $error->getMessage()); return; }
        $previous = array_column($this->canvasProjection()['tables'], 'id');
        $this->canvasTableIds = $ids;
        $this->persistCanvasSelection();
        if ($previous !== []) $this->syncCanvas($previous);
        $this->showTablePicker = false;
        $this->dispatch('erd-canvas-changed');
    }

    public function saveCanvasGroup(): void
    {
        $this->validate(['newTableGroupName' => 'required|string|max:60']);
        try { $ids = RelationalCanvas::validateIds($this->tables, $this->canvasDraft); }
        catch (InvalidArgumentException $error) { $this->addError('canvasDraft', $error->getMessage()); return; }
        $name = trim($this->newTableGroupName);
        if ($name === '') { $this->addError('newTableGroupName', 'Enter a group name.'); return; }
        $existing = array_search($name, array_column($this->tableGroups, 'name'), true);
        $group = ['id' => $existing === false ? bin2hex(random_bytes(6)) : $this->tableGroups[$existing]['id'], 'name' => $name, 'tableIds' => $ids];
        if ($existing === false) $this->tableGroups[] = $group; else $this->tableGroups[$existing] = $group;
        $this->newTableGroupName = ''; $this->persistCanvasSelection();
    }

    public function useCanvasGroup(string $id): void
    {
        $group = collect($this->tableGroups)->firstWhere('id', $id);
        abort_if($group === null, 404);
        $this->canvasDraft = array_values(array_intersect($group['tableIds'], array_column($this->tables, 'id')));
    }

    public function revealRelatedTable(string $sourceId, string $targetId, ?array $position = null): void
    {
        $view = $this->canvasProjection();
        $shownIds = array_column($view['tables'], 'id');
        abort_unless(in_array($sourceId, $shownIds, true), 422);
        if (in_array($targetId, $shownIds, true)) return;
        abort_unless(in_array($targetId, array_column($view['boundary'][$sourceId] ?? [], 'id'), true), 422);
        $byId = array_column($this->tables, null, 'id');
        try {
            $point = RelationalCanvas::revealPosition($byId[$targetId], $byId[$sourceId], $view['tables'],
                fn ($t) => RelationalTableNodeProjector::dimensions($t, $this->sourceDiagramId === null, RelationalViewState::mode($this->tableView, $t['id'])), $position);
        } catch (InvalidArgumentException $error) { $this->dispatch('relational-edit-rejected', message: $error->getMessage()); return; }
        foreach ($this->tables as &$table) if ($table['id'] === $targetId) { $table['x'] = $point['x']; $table['y'] = $point['y']; }
        unset($table);
        $this->canvasTableIds = [...$shownIds, $targetId];
        $this->persistCurrentData(); $this->persistCanvasSelection(); $this->syncCanvas($shownIds);
        $this->dispatch('erd-canvas-changed');
    }

    private function persistCanvasSelection(): void
    {
        $diagram = $this->savedDiagram(); $data = $diagram->data ?? [];
        $data['visualization']['canvas'] = ['tableIds' => $this->canvasTableIds, 'groups' => $this->tableGroups];
        $diagram->update(['data' => $data]);
    }

    public function regenerate(ErToRelationalTransformer $transformer): void
    {
        abort_if($this->sourceDiagramId === null, 403);

        $oldTableIds = array_column($this->canvasProjection()['tables'], 'id');
        $visualization = $this->savedDiagram()->data['visualization'] ?? null;
        $source = Diagram::query()
            ->whereKey($this->sourceDiagramId)
            ->where('type', Diagram::TYPE_ENTITY_RELATIONSHIP)
            ->firstOrFail();

        $data = $transformer->transform($source->data ?? []);
        if ($visualization !== null) $data['visualization'] = $visualization;

        DB::transaction(function () use ($data) {
            Diagram::query()
                ->whereKey($this->diagramId)
                ->where('type', Diagram::TYPE_RELATIONAL)
                ->where('source_diagram_id', $this->sourceDiagramId)
                ->firstOrFail()
                ->update(['data' => $data]);
        });

        $this->sourceFingerprint = $data['sourceFingerprint'] ?? null;
        $this->fillFromData($data);
        if ($oldTableIds !== [] && $this->tables !== []) {
            $this->syncCanvas($oldTableIds);
            $this->flowFitView();
        }
        $this->dispatch('relational-regenerated');
    }

    #[Renderless]
    public function onNodeDragEnd(string $nodeId, array $position): void
    {
        if (! is_numeric($position['x'] ?? null) || ! is_numeric($position['y'] ?? null)) {
            return;
        }

        foreach ($this->tables as &$table) {
            if ($table['id'] !== $nodeId) {
                continue;
            }

            $previousEdges = array_column($this->buildVisibleEdges(), null, 'id');
            $table['x'] = max(-10000, min(10000, (int) round($position['x'])));
            $table['y'] = max(-10000, min(10000, (int) round($position['y'])));
            $savedPosition = ['x' => $table['x'], 'y' => $table['y']];
            unset($table);

            $this->persistCurrentData();
            // Flow already moved this table and its connected paths locally.
            // Only reconcile rounding/bounds; rebuilding the graph on every
            // drop reinitializes controls and redraws unrelated relationships.
            $this->flowUpdateNode($nodeId, ['position' => $savedPosition]);
            $changedEdges = array_values(array_filter($this->buildVisibleEdges(), fn (array $edge): bool =>
                ($edge['source'] === $nodeId || $edge['target'] === $nodeId)
                && $edge !== ($previousEdges[$edge['id']] ?? null)));
            if ($changedEdges !== []) {
                $this->dispatch('erd-sync-drag-edges', edges: $changedEdges);
            }
            return;
        }
        unset($table);
    }

    public function updateColumnType(string $tableId, string $columnId, string $type): void
    {
        $this->applyColumnEdit((new RelationalColumnUpdater)->type($this->tables, $this->dialect, $tableId, $columnId, $type));
    }

    public function updateColumnSize(
        string $tableId,
        string $columnId,
        int|string|null $size,
        int|string|null $scale = null,
    ): void {
        $this->applyColumnEdit((new RelationalColumnUpdater)->size($this->tables, $this->dialect, $tableId, $columnId, $size, $scale));
    }

    public function setDialect(string $dialect): void
    {
        if (! DataTypeCatalog::has($dialect) || $dialect === $this->dialect) {
            return;
        }

        $this->dialect = $dialect;
        $this->tables = (new RelationalColumnUpdater)->dialect($this->tables, $dialect);
        $this->persistDialectOnSource();
        $this->commitLogicalEdit();

        $this->dispatch(
            'relational-dialect-warning',
            message: 'Database changed to '.DataTypeCatalog::DIALECTS[$dialect]['label']
                .'. Some types may have been adjusted; review the columns.',
        );
    }

    public function toggleColumnNullable(string $tableId, string $columnId): void
    {
        $tables = (new RelationalColumnUpdater)->toggleNullable($this->tables, $tableId, $columnId);
        if ($tables === null) {
            $this->dispatch('relational-edit-rejected', message: 'A primary key cannot accept NULL.');

            return;
        }

        $this->applyColumnEdit($tables);
    }

    private function applyColumnEdit(?array $tables): void
    {
        if ($tables === null) {
            return;
        }

        $this->tables = $tables;
        $this->commitLogicalEdit();
    }

    public function openSqlPreview(RelationalSqlGenerator $generator): void
    {
        $this->showSql = true;
        $this->sqlError = null;
        $this->sqlPreview = '';

        try {
            $this->sqlPreview = $generator->generate($this->sqlData());
        } catch (InvalidArgumentException $exception) {
            $this->sqlError = $exception->getMessage();
        }
    }

    #[Locked]
    public ?string $draftPath = null;

    public bool $showDraftNotice = false;

    public bool $showTableCreator = false;

    public string $newTableName = '';

    #[Locked]
    public array $draftWarnings = [];

    #[Locked]
    public ?string $draftError = null;

    public function generateBlueprintDraft(BlueprintDraftGenerator $generator, BlueprintDraftWriter $writer): void
    {
        $this->showDraftNotice = true;
        $this->draftPath = null;
        $this->draftError = null;
        $this->draftWarnings = [];
        // Read current saved state: the browser cannot supply a path or YAML payload.
        $diagram = Diagram::query()->whereKey($this->diagramId)
            ->where('type', Diagram::TYPE_RELATIONAL)->firstOrFail();
        try {
            $draft = $generator->generate($diagram->data ?? [], fromEr: $diagram->source_diagram_id !== null);
            $this->draftPath = $writer->write($diagram->id, $draft['yaml']);
            $this->draftWarnings = $draft['warnings'];
        } catch (InvalidArgumentException $exception) {
            $this->draftError = $exception->getMessage();
        } catch (\Throwable $exception) {
            report($exception);
            $this->draftError = 'Could not save the draft. Check write permissions for the blueprints directory in the project root.';
        }
    }

    public function downloadSql(RelationalSqlGenerator $generator): StreamedResponse
    {
        $sql = $generator->generate($this->sqlData());

        return response()->streamDownload(
            static function () use ($sql): void {
                echo $sql;
            },
            'relational-model-'.$this->dialect.'.sql',
            ['Content-Type' => 'application/sql; charset=UTF-8'],
        );
    }

    private function sqlData(): array
    {
        return [
            'projectName' => $this->sourceDiagramName,
            'dialect' => $this->dialect,
            'tables' => $this->graphTables(),
            'foreignKeys' => $this->graphKeys(),
        ];
    }

    public bool $showStructureEditor = false;

    private function authorizeStructureEdit(): void
    {
        abort_unless($this->sourceDiagramId === null && Diagram::query()
            ->whereKey($this->diagramId)->where('type', Diagram::TYPE_RELATIONAL)
            ->whereNull('source_diagram_id')->exists(), 403);
    }

    public function openStructureEditor(): void
    {
        $this->showStructureEditor = true;
    }

    public function createGuidedRelationship(array $plan): bool
    {
        return $this->editStructure(fn (RelationalStructureEditor $editor) => (new GuidedRelationshipBuilder)->apply($editor, $plan, $this->dialect));
    }

    public function previewGuidedRelationship(array $plan): array
    {
        $this->authorizeStructureEdit();
        $editor = new RelationalStructureEditor($this->tables, $this->foreignKeys);
        try {
            (new GuidedRelationshipBuilder)->apply($editor, $plan, $this->dialect);
            $draft = (new BlueprintDraftGenerator)->generate(['dialect' => $this->dialect, 'tables' => $editor->tables, 'foreignKeys' => $editor->foreignKeys]);

            return ['ok' => true] + $draft;
        } catch (InvalidArgumentException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }
    }

    private function editStructure(callable $edit): bool
    {
        $this->authorizeStructureEdit();
        $editor = new RelationalStructureEditor($this->tables, $this->foreignKeys);
        try {
            $edit($editor);
        } catch (InvalidArgumentException $exception) {
            $this->dispatch('relational-edit-rejected', message: $exception->getMessage());

            return false;
        }
        $previous = array_column($this->tables, 'id');
        $this->tables = $editor->tables;
        $this->foreignKeys = $editor->foreignKeys;
        if ($this->canvasTableIds !== null) {
            $this->canvasTableIds = array_values(array_unique([...$this->canvasTableIds, ...array_diff(array_column($this->tables, 'id'), $previous)]));
            $this->persistCanvasSelection();
        }
        $this->persistCurrentData(markCustomized: true);
        if ($previous !== []) {
            $this->syncCanvas($previous);
        }
        $this->dispatch('relational-saved');

        return true;
    }

    public function openTableCreator(): void
    {
        $this->authorizeStructureEdit();
        $this->showTableCreator = true;
        $this->newTableName = '';
    }

    public function createBoardTable(): void
    {
        $this->validate(['newTableName' => 'required|string|max:80']);
        $before = count($this->tables);
        $this->addTable($this->newTableName);
        if (count($this->tables) > $before) {
            $this->showTableCreator = false;
            $this->flowFitView();
        }
    }

    public function setColumnKey(string $tableId, string $columnId, string $key): void
    {
        $this->editStructure(fn (RelationalStructureEditor $editor) => $editor->setColumnKey($tableId, $columnId, $key));
    }

    public function addTable(string $name): void
    {
        $this->editStructure(fn (RelationalStructureEditor $editor) => $editor->addTable($name, $this->dialect));
    }

    public function renameTable(string $tableId, string $name): void
    {
        $this->editStructure(fn (RelationalStructureEditor $editor) => $editor->renameTable($tableId, $name));
    }

    public function addColumn(string $tableId, string $name, string $type = 'varchar', string $key = ''): void
    {
        $this->editStructure(fn (RelationalStructureEditor $editor) => $editor->addColumn($tableId, $name, $type, $key, $this->dialect));
    }

    public function renameColumn(string $tableId, string $columnId, string $name): void
    {
        $this->editStructure(fn (RelationalStructureEditor $editor) => $editor->renameColumn($tableId, $columnId, $name));
    }

    public function addRelationship(string $name, string $fromTable, array $fromColumns, string $toTable, array $toColumns): void
    {
        $this->editStructure(fn (RelationalStructureEditor $editor) => $editor->addRelationship($name, $fromTable, $fromColumns, $toTable, $toColumns));
    }

    public function renameRelationship(string $id, string $name): void
    {
        $this->editStructure(fn (RelationalStructureEditor $editor) => $editor->renameRelationship($id, $name));
    }

    public function deleteRelationship(string $id): void
    {
        $this->authorizeStructureEdit();
        $this->removeForeignKeysWhere(fn (array $key): bool => $key['id'] === $id);
        $this->commitLogicalEdit();
    }

    public function deleteColumn(string $tableId, string $columnId): void
    {
        $this->authorizeStructureEdit();
        foreach ($this->tables as &$table) {
            if ($table['id'] !== $tableId) {
                continue;
            }
            $column = collect($table['columns'])->firstWhere('id', $columnId);
            if ($column === null) {
                return;
            }
            if (count($table['columns']) === 1) {
                $this->dispatch('relational-edit-rejected', message: 'A table must contain at least one column. Delete the table to remove it.');

                return;
            }
            $table['columns'] = array_values(array_filter($table['columns'], fn (array $item): bool => $item['id'] !== $columnId));
            $table['primaryKey'] = array_values(array_diff($table['primaryKey'], [$column['name']]));
            $table['uniqueKeys'] = array_values(array_filter($table['uniqueKeys'] ?? [], fn (array $key): bool => ! in_array($column['name'], $key, true)));
            unset($table);
            $this->removeForeignKeysWhere(fn (array $key): bool => ($key['fromTable'] === $tableId && (($key['fromColumnId'] ?? '') === $columnId || $key['fromColumn'] === $column['name']))
                || ($key['toTable'] === $tableId && (($key['toColumnId'] ?? '') === $columnId || $key['toColumn'] === $column['name'])));
            $this->commitLogicalEdit();

            return;
        }
    }

    public function deleteSelection(array $tableIds, array $edgeIds = []): void
    {
        $this->authorizeStructureEdit();
        $selectedKeys = [];
        $visibleKeys = $this->canvasProjection()['foreignKeys'];
        foreach ($this->buildEdges() as $index => $edge) {
            if (in_array($edge['id'], $edgeIds, true)) {
                $selectedKeys[] = $visibleKeys[$index];
            }
        }
        $previous = array_column($this->tables, 'id');
        $this->tables = array_values(array_filter($this->tables, fn (array $table): bool => ! in_array($table['id'], $tableIds, true)));
        $this->removeForeignKeysWhere(fn (array $key): bool => in_array($key['fromTable'], $tableIds, true)
            || in_array($key['toTable'], $tableIds, true) || in_array($key, $selectedKeys, true));
        $this->persistCurrentData(markCustomized: true);
        $this->syncCanvas($previous);
        $this->dispatch('relational-saved');
    }

    private function removeForeignKeysWhere(callable $matches): void
    {
        $groups = [];
        foreach ($this->foreignKeys as $key) {
            if ($matches($key) && ! empty($key['relationshipName'])) {
                $groups[] = [$key['fromTable'], $key['toTable'], $key['relationshipName']];
            }
        }
        $this->foreignKeys = array_values(array_filter($this->foreignKeys, fn (array $key): bool => ! $matches($key)
            && ! in_array([$key['fromTable'], $key['toTable'], $key['relationshipName'] ?? null], $groups, true)));
        foreach ($this->tables as &$table) {
            foreach ($table['columns'] as &$column) {
                $key = collect($this->foreignKeys)->first(fn (array $key): bool => $key['fromTable'] === $table['id'] && $key['fromColumn'] === $column['name']);
                if ($key === null) {
                    $column['key'] = implode('/', array_filter(explode('/', $column['key'] ?? ''), fn (string $flag): bool => $flag !== 'FK'));
                    $column['references'] = null;
                }
            }
            unset($column);
        }
        unset($table);
    }

    public function save(): void
    {
        $this->persistCurrentData();
        $this->dispatch('relational-saved');
    }

    public function organizeBoard(array $geometry = []): void
    {
        $view = $this->canvasProjection();
        $positions = RelationalGraphLayout::positions($view['tables'], $view['foreignKeys'], function (array $table) use ($geometry): array {
            $size = $geometry[$table['id']] ?? RelationalTableNodeProjector::dimensions(
                $this->tableForView($table), $this->sourceDiagramId === null, RelationalViewState::mode($this->tableView, $table['id']));
            if (!is_array($size) || !is_numeric($size['width'] ?? null) || !is_numeric($size['height'] ?? null)) {
                $size = ['width' => 380, 'height' => 96];
            }
            return ['width' => max(100, min(2000, (float) ($size['width'] ?? 380))),
                'height' => max(60, min(20000, (float) ($size['height'] ?? 96)))];
        });

        foreach ($this->tables as &$table) {
            if (isset($positions[$table['id']])) {
                $table['x'] = $positions[$table['id']]['x'];
                $table['y'] = $positions[$table['id']]['y'];
            }
        }
        unset($table);

        $this->persistCurrentData();
        $this->syncCanvas();
        $this->flowFitView();
    }

    public function getJsonPreviewProperty(): string
    {
        return json_encode([
            '_comment' => 'Project: '.$this->sourceDiagramName.' | Model: '.$this->diagramName,
            'dialect' => $this->dialect,
            'tables' => $this->graphTables(),
            'foreignKeys' => $this->graphKeys(),
            'warnings' => $this->warnings,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /** Filename used by the modal's JSON download action. */
    protected function jsonFileName(): string
    {
        return 'relational-model.json';
    }

    public function buildNodes(): array
    {
        $hiddenIds = $this->hideLaravelTables ? $this->laravelTableIds : [];

        return array_map(fn (array $table): array => RelationalTableNodeProjector::node($this->tableForView($table), $this->sourceDiagramId === null, RelationalViewState::mode($this->tableView, $table['id']))
            + ['hidden' => isset($hiddenIds[$table['id']])], $this->canvasProjection()['tables']);
    }

    public function buildEdges(): array
    {
        $view = $this->canvasProjection();
        $edges = (new RelationalForeignKeyEdgeProjector)->build($view['tables'], $view['foreignKeys'], RelationalTableNodeProjector::WIDTH, $this->tableView);

        return $edges;
    }

    private function tableForView(array $table): array
    {
        $table['relationshipColumns'] = []; $table['foreignKeyCount'] = 0; $table['incidentCount'] = 0;
        foreach ($this->canvasProjection()['foreignKeys'] as $key) {
            if ($key['fromTable'] === $table['id']) $table['incidentCount']++;
            if ($key['toTable'] === $table['id']) $table['incidentCount']++;
        }
        foreach ($this->graphKeys() as $key) {
            if ($key['fromTable'] === $table['id']) { $table['relationshipColumns'][] = $key['fromColumn']; $table['foreignKeyCount']++; }
            if ($key['toTable'] === $table['id']) $table['relationshipColumns'][] = $key['toColumn'];
        }
        $table['relatedTables'] = $this->canvasProjection()['boundary'][$table['id']] ?? [];
        return $table;
    }

    #[Renderless]
    public function setGlobalView(string $mode): void
    {
        abort_unless(in_array($mode, RelationalViewState::MODES, true), 422);
        $this->tableView['defaultMode'] = $mode; $this->tableView['overrides'] = [];
        $this->persistView();
    }

    #[Renderless]
    public function setTableView(string $id, string $mode): void
    {
        abort_unless(in_array($mode, RelationalViewState::MODES, true) && in_array($id, array_column($this->tables, 'id'), true), 422);
        $this->tableView['overrides'][$id] = $mode;
        $this->persistView();
    }

    #[Renderless]
    public function setViewOption(string $option, bool $enabled): void
    {
        abort_unless(in_array($option, ['groupParallelRelationships', 'showColumnNamesOnEdges', 'semanticZoom'], true), 422);
        $this->tableView[$option] = $enabled;
        $this->persistView();
    }

    private function persistView(): void
    {
        $diagram = Diagram::query()->whereKey($this->diagramId)->where('type', Diagram::TYPE_RELATIONAL)
            ->where('source_diagram_id', $this->sourceDiagramId)->firstOrFail();
        $data = $diagram->data ?? [];
        $data['visualization']['tableView'] = $this->tableView;
        $diagram->update(['data' => $data]);
    }

    private function buildVisibleEdges(): array
    {
        $hiddenIds = $this->hideLaravelTables ? $this->laravelTableIds : [];

        return array_values(array_filter($this->buildEdges(), fn (array $edge): bool => ! isset($hiddenIds[$edge['source']])
            && ! isset($hiddenIds[$edge['target']])));
    }

    #[Computed]
    public function laravelTableIds(): array
    {
        if ($this->databaseImportConnection === null) {
            return [];
        }

        $prefix = (string) config("database.connections.{$this->databaseImportConnection}.prefix", '');
        $filter = new LaravelTableFilter;

        $ids = [];
        foreach ($this->tables as $table) {
            if ($filter->isInternal($table['name'], $prefix)) {
                $ids[$table['id']] = true;
            }
        }

        return $ids;
    }

    public function toggleLaravelTables(): void
    {
        if ($this->laravelTableIds === [] && ! $this->hideLaravelTables) {
            return;
        }

        $this->hideLaravelTables = ! $this->hideLaravelTables;
        foreach (array_keys($this->laravelTableIds) as $id) {
            if ($this->hideLaravelTables) {
                $this->flowHideNode($id);
            } else {
                $this->flowShowNode($id);
            }
        }
        $this->flowFromObject(['edges' => $this->buildVisibleEdges()]);
    }

    public function render(RelationalDiagramDriftAnalyzer $drift): View
    {
        $report = $this->sourceDiagramId === null ? ['outdated' => false, 'changes' => []] : $drift->report($this->sourceDiagramData(), [
            'dialect' => $this->dialect,
            'tables' => $this->graphTables(),
            'foreignKeys' => $this->graphKeys(),
            'customized' => $this->isCustomized,
            'sourceFingerprint' => $this->sourceFingerprint,
        ]);

        $nodes = $this->buildNodes(); $edges = $this->buildVisibleEdges();
        $this->reduceCanvasPayload();
        return view('erd::livewire.relational-board', [
            'nodes' => $nodes,
            'edges' => $edges,
            'isOutdated' => $report['outdated'],
            'drift' => $report['changes'],
        ]);
    }

    private function sourceDiagramData(): array
    {
        return Diagram::query()
            ->whereKey($this->sourceDiagramId)
            ->where('type', Diagram::TYPE_ENTITY_RELATIONSHIP)
            ->firstOrFail()
            ->data ?? [];
    }

    private function fillFromData(array $data): void
    {
        $this->canvasPayloadReduced = false;
        $this->canvasTableIds = $data['visualization']['canvas']['tableIds'] ?? null;
        $this->tableGroups = $data['visualization']['canvas']['groups'] ?? [];
        $this->tableView = RelationalViewState::normalize($data['visualization']['tableView'] ?? []);
        $this->tables = array_values($data['tables'] ?? []);
        $this->foreignKeys = array_values($data['foreignKeys'] ?? []);
        $this->warnings = array_values($data['warnings'] ?? []);
        $this->isCustomized = (bool) ($data['customized'] ?? false);
        $this->dialect = DataTypeCatalog::has($data['dialect'] ?? '') ? $data['dialect'] : 'mysql';

        $this->tables = (new RelationalColumnUpdater)->dialect($this->tables, $this->dialect);
    }

    private function persistCurrentData(bool $markCustomized = false): void
    {
        $diagram = Diagram::query()
            ->whereKey($this->diagramId)
            ->where('type', Diagram::TYPE_RELATIONAL)
            ->where('source_diagram_id', $this->sourceDiagramId)
            ->firstOrFail();

        if ($markCustomized && $this->sourceDiagramId === null) {
            $editor = new RelationalStructureEditor($this->tables, $this->foreignKeys);
            $editor->refreshCardinalities();
            $this->tables = $editor->tables;
            $this->foreignKeys = $editor->foreignKeys;
        }
        $data = $diagram->data ?? [];
        $data['dialect'] = $this->dialect;
        $data['tables'] = $this->tables;
        $data['foreignKeys'] = $this->foreignKeys;
        $data['warnings'] = $this->warnings;
        $data['customized'] = $markCustomized || (bool) ($data['customized'] ?? false);
        $diagram->update(['data' => $data]);
        $this->isCustomized = $data['customized'];
    }

    private function commitLogicalEdit(): void
    {
        $this->persistCurrentData(markCustomized: true);
        $this->syncCanvas();
        $this->dispatch('relational-saved');
    }

    /** Store the dialect on the ER source that the project exports. */
    private function persistDialectOnSource(): void
    {
        if ($this->sourceDiagramId === null) {
            return;
        }

        $source = Diagram::query()
            ->whereKey($this->sourceDiagramId)
            ->where('type', Diagram::TYPE_ENTITY_RELATIONSHIP)
            ->firstOrFail();
        $data = $source->data ?? [];
        $data['dialect'] = $this->dialect;
        $source->update(['data' => $data]);
    }

    private function syncCanvas(?array $previousTableIds = null): void
    {
        // Replacing all nodes leaves x-for with old references for unchanged IDs.
        // Update those nodes individually to keep their controls reactive.
        $nodes = $this->buildNodes();
        $previousTableIds ??= $this->canvasTableIds ?? array_column($this->tables, 'id');
        $currentTableIds = array_column($nodes, 'id');
        $removed = array_values(array_diff($previousTableIds, $currentTableIds));
        if ($removed !== []) {
            $this->flowRemoveNodes($removed);
        }

        $added = array_values(array_filter($nodes, fn (array $node): bool => ! in_array($node['id'], $previousTableIds, true)));
        if ($added !== []) {
            $this->flowAddNodes($added);
        }

        foreach ($nodes as $node) {
            if (! in_array($node['id'], $previousTableIds, true)) {
                continue;
            }
            $this->flowUpdateNode($node['id'], [
                'position' => $node['position'],
                'dimensions' => $node['dimensions'],
                'data' => $node['data'],
            ]);
            if ($node['hidden']) {
                $this->flowHideNode($node['id']);
            }
        }

        // Edges may change handles or disappear after a column edit. Restore
        // them without replacing the live nodes.
        $this->flowFromObject(['edges' => $this->buildVisibleEdges()]);
    }

    public function updateColumnCustomType(string $tableId, string $columnId, string $value): void
    {
        try {
            $tables = (new RelationalColumnUpdater)->customType($this->tables, $this->dialect, $tableId, $columnId, $value);
        } catch (InvalidArgumentException $exception) {
            $this->dispatch('relational-edit-rejected', message: $exception->getMessage());

            return;
        }

        $this->applyColumnEdit($tables);
    }

    public function updateColumnEnumValues(string $tableId, string $columnId, string|array $value): void
    {
        try {
            $this->applyColumnEdit((new RelationalColumnUpdater)->enumValues($this->tables, $this->dialect, $tableId, $columnId, $value));
        } catch (InvalidArgumentException $exception) {
            $this->dispatch('relational-edit-rejected', message: $exception->getMessage());
        }
    }
}
