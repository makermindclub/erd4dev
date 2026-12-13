<main data-structure-editable="{{ $sourceDiagramId === null ? 'true' : 'false' }}" class="erd-workspace relational-board flex h-screen flex-col overflow-hidden bg-slate-950 text-slate-100"
x-data="{
    viewState: @js($tableView),
    semanticZoomLevel: 1,
    setGlobalView(mode) {
        this.viewState.defaultMode = mode; this.viewState.overrides = {};
        this.$wire.setGlobalView(mode); this.$dispatch('erd-view-change');
    },
    setIndividualView(id, mode) {
        this.viewState.overrides[id] = mode;
        this.$wire.setTableView(id, mode); this.$dispatch('erd-view-change', { nodeId: id });
    },
    setViewOption(option, enabled) {
        this.viewState[option] = enabled;
        this.$wire.setViewOption(option, enabled); this.$dispatch('erd-view-change');
    },
    arrangeRelational() {
        const flow = window.Alpine.$data(this.$el.closest('.relational-board').querySelector('.flow-container'));
        this.$wire.organizeBoard(Object.fromEntries(flow.nodes.map(node => [node.id, node.dimensions])));
    },
    dialect: @js($dialect),
    catalog: @js(\Makermind\Erd4dev\Support\DataTypeCatalog::forJs()),
    typeKind(type) { return this.catalog[this.dialect].kinds[type] ?? null; },
    shortcutsCleanup: null,
    destroy() { this.shortcutsCleanup?.destroy(); },
    guideOpen: false,
    modelInfoOpen: false,
    notice: '',
    noticeKind: 'success',
    noticeTimer: null,
    showNotice(message, kind = 'success') {
        this.notice = message;
        this.noticeKind = kind;
        window.clearTimeout(this.noticeTimer);
        this.noticeTimer = window.setTimeout(() => this.notice = '', 2800);
    },
    dialectNotice: '',
    dialectTimer: null,
    showDialectNotice(message) {
        this.dialectNotice = message;
        window.clearTimeout(this.dialectTimer);
        this.dialectTimer = window.setTimeout(() => this.dialectNotice = '', 7000);
    },
    typeGroups: [
        { label: 'Integers', types: ['tinyint', 'smallint', 'integer', 'bigint'] },
        { label: 'Decimals', types: ['decimal', 'numeric', 'float', 'double', 'money'] },
        { label: 'Text', types: ['char', 'varchar', 'nchar', 'nvarchar', 'text', 'mediumtext', 'longtext'] },
        { label: 'Date and time', types: ['date', 'time', 'datetime', 'timestamp'] },
        { label: 'Binary', types: ['binary', 'varbinary', 'blob'] },
        { label: 'Other', types: ['boolean', 'uuid', 'json', 'xml', 'enum', 'custom'] },
    ],
}"
    x-init="shortcutsCleanup = window.installBoardShortcuts($el, $wire, 'relational')"
    @relational-saved.window="showNotice('Changes saved to the relational model only.')"
    @relational-regenerated.window="showNotice('Relational model regenerated from ER.')"
    @relational-edit-rejected.window="showNotice($event.detail.message, 'warning')"
    @relational-dialect-warning.window="showDialectNotice($event.detail.message)">
    <x-erd::board-header mode="relational" :diagram-name="$diagramName" :dialect="$dialect" :has-draft-notice="(bool) ($draftPath || $draftError)" :source-diagram-id="$sourceDiagramId"
        :show-laravel-tables-toggle="$hideLaravelTables || $this->laravelTableIds !== []" :hide-laravel-tables="$hideLaravelTables"
        :source-diagram-name="$sourceDiagramName" :tables-count="count($tables)"
        :columns-count="collect($tables)->sum(fn (array $table) => count($table['columns']))"
        :foreign-keys-count="count($foreignKeys)">
        <x-slot:modelNotice>
            <button type="button" class="rel-model-info-button" x-ref="modelInfoTrigger" @click="modelInfoOpen = true; $nextTick(() => $refs.modelInfoClose.focus())"
                :aria-expanded="String(modelInfoOpen)" aria-haspopup="dialog" aria-controls="model-information" aria-label="Model information and notices">
                <svg viewBox="0 0 20 20" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="10" cy="10" r="8"/><path d="M10 9v5m0-9v1"/></svg> {{ count($warnings) + ($isOutdated ? 1 : 0) ? 'Notices · '.(count($warnings) + ($isOutdated ? 1 : 0)) : 'Info' }}
            </button>
        </x-slot:modelNotice>
    </x-erd::board-header>

    <div class="rel-view-toolbar" aria-label="Table View">
        <button type="button" wire:click="openTablePicker" class="rel-table-picker-toggle">Tables · {{ count($tables) }}/{{ count($tableCatalog) }}</button>
        <label>Table View <select aria-label="Table View" :value="viewState.defaultMode" @change="setGlobalView($event.target.value)">
            <option value="compact">Compact View</option><option value="keys">Keys Only</option><option value="full">Full View</option>
        </select></label>
        <button type="button" @click="setGlobalView('compact')">Collapse All Tables</button>
        <button type="button" @click="setGlobalView('full')">Expand All Tables</button>
        <label><input type="checkbox" :checked="viewState.groupParallelRelationships" @change="setViewOption('groupParallelRelationships', $event.target.checked)"> Group Parallel Relationships</label>
        <label><input type="checkbox" :checked="viewState.showColumnNamesOnEdges" @change="setViewOption('showColumnNamesOnEdges', $event.target.checked)"> Column names on edges</label>
        <label><input type="checkbox" :checked="viewState.semanticZoom" @change="setViewOption('semanticZoom', $event.target.checked)"> Semantic Zoom</label>
    </div>

    @if ($showTablePicker)
        <div class="rel-modal rel-canvas-picker" role="dialog" aria-modal="true" aria-labelledby="canvas-picker-title"
            x-data="{ search: '', choices: @js($tableCatalog) }" @keydown.escape.window="$wire.showTablePicker = false" @click.self="$wire.showTablePicker = false">
            <div class="rel-modal-card">
                <header><strong id="canvas-picker-title">Tables on this canvas</strong><button type="button" wire:click="$set('showTablePicker', false)" aria-label="Close table picker">×</button></header>
                <div class="rel-structure-body">
                    <p class="rel-structure-help">Start with a focused selection. Other tables and relationships remain in the model, ready to reveal from each table.</p>
                    <label class="rel-picker-search">Find tables<input type="search" x-model="search" placeholder="Search by table name" aria-label="Find tables"></label>
                    @if ($tableGroups)
                        <div class="rel-canvas-groups" aria-label="Saved table groups">
                            @foreach ($tableGroups as $group)
                                <button type="button" wire:key="canvas-group-{{ $group['id'] }}" wire:click="useCanvasGroup(@js($group['id']))">{{ $group['name'] }} <small>{{ count($group['tableIds']) }}</small></button>
                            @endforeach
                        </div>
                    @endif
                    <div class="rel-picker-tools"><button type="button" @click="$wire.canvasDraft = [...new Set([...$wire.canvasDraft, ...choices.filter(t => t.name.toLowerCase().includes(search.toLowerCase())).map(t => t.id)])]">Select matches</button><button type="button" @click="$wire.canvasDraft = @js(array_column($tableCatalog, 'id'))">Select all</button><button type="button" @click="$wire.canvasDraft = []">Clear</button><span><b x-text="$wire.canvasDraft.length"></b> selected</span></div>
                    <div class="rel-table-options">
                        @foreach ($tableCatalog as $table)
                            <label wire:key="canvas-choice-{{ $table['id'] }}" data-table-name="{{ $table['name'] }}" x-show="$el.dataset.tableName.toLowerCase().includes(search.toLowerCase())">
                                <input type="checkbox" wire:model="canvasDraft" value="{{ $table['id'] }}"><span>{{ $table['name'] }}</span><small>{{ $table['columns'] }} columns</small>
                            </label>
                        @endforeach
                    </div>
                    @error('canvasDraft')<p class="erd-field-error" role="alert">{{ $message }}</p>@enderror
                    <form wire:submit="saveCanvasGroup" class="rel-save-table-group"><input wire:model="newTableGroupName" maxlength="60" placeholder="Name this group (optional)" aria-label="Table group name"><button type="submit">Save group</button></form>
                    @error('newTableGroupName')<p role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="rel-modal-actions"><button type="button" wire:click="applyCanvasSelection" wire:loading.attr="disabled">Show selected tables</button></div>
            </div>
        </div>
    @endif

    <div x-show="modelInfoOpen" x-cloak class="rel-modal rel-model-information" id="model-information" role="dialog" aria-modal="true" aria-labelledby="model-information-title"
        @click.self="modelInfoOpen = false; $refs.modelInfoTrigger.focus()"
        @keydown.escape.window="if (modelInfoOpen) { modelInfoOpen = false; $refs.modelInfoTrigger.focus(); }"
        @keydown.tab="const buttons = [...$el.querySelectorAll('button,a,summary')].filter(el => el.getClientRects().length); if ($event.shiftKey && $event.target === buttons[0]) { $event.preventDefault(); buttons.at(-1).focus(); } else if (!$event.shiftKey && $event.target === buttons.at(-1)) { $event.preventDefault(); buttons[0].focus(); }">
        <div class="rel-modal-card">
            <header><strong id="model-information-title">Model information</strong><button type="button" x-ref="modelInfoClose" @click="modelInfoOpen = false; $refs.modelInfoTrigger.focus()" aria-label="Close model information">×</button></header>
            <div class="rel-structure-body">
                <div class="board-origin-status">
                    @if ($sourceDiagramId)
                        <strong>Linked to ER</strong><span>Structure comes from {{ $sourceDiagramName }}.</span><a wire:navigate href="{{ route('erd.boards.er', $sourceDiagramId) }}">Edit in ER</a>
                    @else
                        <strong>Independent model</strong><span>Edit the imported structure here. The source database stays unchanged.</span>
                    @endif
                </div>

                @if ($warnings !== [])
                    <section class="rel-import-notes">
                        <h3>Import notes ({{ count($warnings) }})</h3>
                        <p>These notes describe the imported snapshot. Your source database has not been changed.</p>
                        <ul>
                            @foreach ($warnings as $index => $warning)
                                <li wire:key="import-note-{{ $index }}">{{ $warning }}</li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if ($isOutdated)
                    {{-- The ER source changed after generation. Show drift and reuse the existing regeneration action and confirmation. --}}
                    <aside class="rel-drift" role="status" aria-live="polite">
                        <span class="rel-drift-icon" aria-hidden="true">!</span>

                        <div class="rel-drift-body">
                            <strong>This relational model is outdated</strong>
                            <p>ER model <b>{{ $sourceDiagramName }}</b> has changed since the last generation. Regenerate to apply its changes.</p>
                            <details>
                                <summary>{{ count($drift) }} {{ count($drift) === 1 ? 'pending change' : 'pending changes' }}</summary>
                                <ul>
                                    @foreach (array_slice($drift, 0, 12) as $change)
                                        <li wire:key="drift-{{ md5($change) }}">{{ $change }}</li>
                                    @endforeach
                                    @if (count($drift) > 12)
                                        <li class="rel-drift-more">and {{ count($drift) - 12 }} more…</li>
                                    @endif
                                </ul>
                            </details>
                            @if ($isCustomized)
                                <p class="rel-drift-note">Manual edits to this board will also be replaced.</p>
                            @endif
                        </div>

                        <button type="button" class="rel-drift-action" wire:click="regenerate"
                            wire:confirm="Regenerating replaces all manual edits with the current ER model. Continue?"
                            wire:loading.attr="disabled" wire:target="regenerate">
                            <span wire:loading.remove wire:target="regenerate">Regenerate from ER</span>
                            <span wire:loading wire:target="regenerate">Regenerating…</span>
                        </button>
                    </aside>
                @endif

            </div>
        </div>
    </div>

    <div x-show="guideOpen" x-cloak class="rel-guide" @keydown.escape.window="guideOpen = false">
        <p><kbd>Ctrl/Cmd + S</kbd> saves. @if ($sourceDiagramId === null) <kbd>Delete</kbd> removes the selection. Use <strong>New table</strong> to edit table names and columns directly on the board. Configure FKs in <strong>Relationships</strong>. @endif</p>
        @if ($sourceDiagramId)
        <div>
            <span class="rel-guide-step">1</span>
            <p><strong>ER describes the domain</strong><small>Entities, attributes, roles and cardinalities.</small></p>
        </div>
        <span class="rel-guide-arrow">→</span>
        <div>
            <span class="rel-guide-step">2</span>
            <p><strong>Relational implements</strong><small>PKs, FKs, nullability and junction tables.</small></p>
        </div>
        <span class="rel-guide-rule">1:N puts the FK on the many side · N:N creates a junction table · 1:1 preserves uniqueness</span>
        @else
            <p>Imported SQL or database snapshot. Edit column types, sizes and nullability on the board. Changes are saved only to this independent relational model.</p>
        @endif
        <button type="button" @click="guideOpen = false" aria-label="Close guide">✕</button>
    </div>

    @if ($showStructureEditor)
        @include('erd::livewire.partials.relational-structure-editor')
    @endif

    <div x-show="$wire.showDraftNotice" x-cloak x-effect="if ($wire.showDraftNotice) $nextTick(() => $refs.draftClose.focus())" class="rel-modal rel-draft-overlay" role="dialog" aria-modal="true" aria-labelledby="draft-title"
        @click.self="$wire.showDraftNotice = false" @keydown.escape.window="$wire.showDraftNotice = false">
        <div class="rel-modal-card">
            <header><strong id="draft-title">{{ $draftError ? 'Could not generate the draft' : 'Blueprint draft generated' }}</strong>
                <button type="button" @click="$wire.showDraftNotice = false" x-ref="draftClose" aria-label="Close draft notification">✕</button>
            </header>
            <div class="rel-structure-body">
                @if ($draftError)<p role="alert">{{ $draftError }}</p>@endif
                @if ($draftPath)
                    <div role="status"><p>File saved to <code class="rel-wrap-path">{{ $draftPath }}</code>.</p></div>
                    <p>Track <code>blueprints/</code> in version control. Review the draft before building it. Blueprint can overwrite existing model files.</p>
                    <pre class="rel-wrap-path">php artisan blueprint:build {{ $draftPath }} --only=models,migrations</pre>
                    <button type="button" class="board-toolbar-button" x-data="{ copied: false, failed: false }" @click="window.copyBoardText(@js('php artisan blueprint:build '.$draftPath.' --only=models,migrations')).then(() => copied = true).catch(() => failed = true)" x-text="failed ? 'Select and copy the command above' : (copied ? 'Command copied' : 'Copy command')">Copy command</button>
                    <p class="rel-structure-help">The database was not changed. You are responsible for running migrations.</p>
                    @if ($draftWarnings)
                        <details><summary>Review {{ count($draftWarnings) }} warnings</summary><ul class="list-disc pl-5">@foreach ($draftWarnings as $warning)<li>{{ $warning }}</li>@endforeach</ul></details>
                    @endif
                @endif
            </div>
        </div>
    </div>

    @if ($sourceDiagramId === null)
        <div x-show="$wire.showTableCreator" x-cloak class="rel-modal" role="dialog" aria-modal="true" aria-labelledby="table-creator-title"
            @click.self="$wire.showTableCreator = false" @keydown.escape.window="$wire.showTableCreator = false">
            <form wire:submit="createBoardTable" class="rel-modal-card">
                <header><strong id="table-creator-title">New table</strong><button type="button" @click="$wire.showTableCreator = false" aria-label="Close new table dialog">✕</button></header>
                <div class="rel-structure-body">
                    <label>Table name<input wire:model="newTableName" required maxlength="80" class="rel-inline-input" aria-label="New table name"></label>
                    @error('newTableName')<p role="alert">{{ $message }}</p>@enderror
                    <p class="rel-structure-help">The table starts with an id primary key. Edit its columns directly on the board.</p>
                </div>
                <div class="rel-modal-actions"><button type="submit" wire:loading.attr="disabled">Create table</button></div>
            </form>
        </div>
    @endif

    <x-erd::json-modal title="Relational model JSON" />

    <div x-show="$wire.showSql" x-cloak class="rel-modal"
        x-data="{
            copySql() {
                return window.copyBoardText(this.$refs.sqlBox.textContent);
            },
        }"
        @click.self="$wire.showSql = false" @keydown.escape.window="$wire.showSql = false">
        <div class="rel-modal-card">
            <header>
                <strong>Relational model SQL · {{ \Makermind\Erd4dev\Support\DataTypeCatalog::DIALECTS[$dialect]['label'] }}</strong>
                <button type="button" @click="$wire.showSql = false" aria-label="Close SQL">✕</button>
            </header>
            @if ($sqlError)
                <p role="alert" class="p-4 text-amber-300">{{ $sqlError }}</p>
            @else
                <pre x-ref="sqlBox">{{ $sqlPreview }}</pre>
                <div class="rel-modal-actions">
                    <button type="button" @click="copySql().then(() => showNotice('SQL copied.')).catch(() => showNotice('Could not copy SQL.', 'warning'))">Copy</button>
                    <button type="button" wire:click="downloadSql" wire:loading.attr="disabled" wire:target="downloadSql">Download .sql</button>
                </div>
            @endif
        </div>
    </div>

    <div x-show="notice" x-cloak x-transition class="rel-notice" :class="{ 'is-warning': noticeKind === 'warning' }" role="status" aria-live="polite">
        <span x-text="noticeKind === 'warning' ? '!' : '✓'"></span>
        <p x-text="notice"></p>
    </div>

    <div x-show="dialectNotice" x-cloak x-transition class="rel-notice rel-notice-stack is-warning" role="status" aria-live="polite">
    <span>!</span>
    <p x-text="dialectNotice"></p>
    </div>


    <section class="relative min-h-0 flex-1 overflow-hidden">
        @if ($tables)
            <x-erd-flow wire:ignore :nodes="$nodes" :edges="$edges" :controls="true" :minimap="true"
                background="dots" default-edge-type="floating"
                :config="[
                    'connectionMode' => 'loose',
                    'nodesDraggable' => true,
                    'nodesConnectable' => false,
                    'edgesReconnectable' => false,
                    'elementsSelectable' => true,
                    'cullingAutoThreshold' => 40,
                    'cullingBuffer' => 120,
                    'edgeLod' => false,
                    'edgeTypes' => [
                        'smoothstep' => \ArtisanFlow\WireFlow\View\Components\WireFlow::js('window.relationalEdgePath'),
                        'relational-self-loop' => \ArtisanFlow\WireFlow\View\Components\WireFlow::js('window.relationalEdgePath'),
                        'floating' => \ArtisanFlow\WireFlow\View\Components\WireFlow::js('window.relationalEdgePath'),
                    ],
                ]"
                @node-drag-end="onNodeDragEnd" style="width: 100%; height: 100%;">
                <x-slot:node>
                    <div x-data="erdRelationalTable" class="rel-table-shell" :data-table-view="mode" :data-erd-details="String(detailsVisible && mode === 'full')">
                    <div class="rel-table-handle" data-flow-handle-id="table-left" data-flow-handle-position="left" data-flow-handle-type="source" aria-hidden="true"></div>
                    <div class="rel-table-handle" data-flow-handle-id="table-right" data-flow-handle-position="right" data-flow-handle-type="source" aria-hidden="true"></div>
                    <div class="rel-table-handle" data-flow-handle-id="table-top" data-flow-handle-position="top" data-flow-handle-type="source" aria-hidden="true"></div>
                    <div class="rel-table-handle" data-flow-handle-id="table-bottom" data-flow-handle-position="bottom" data-flow-handle-type="source" aria-hidden="true"></div>
                    <template x-if="mode === 'compact'">
                        <article class="rel-node rel-node-compact" :style="{ height: estimatedHeight + 'px' }">
                            <header class="rel-node-head">
                                <div class="rel-node-title"><span x-text="node.data.kind === 'associative' ? 'associative table' : 'table'"></span><strong x-text="node.data.name"></strong></div>
                                <button type="button" class="rel-view-toggle nodrag" aria-label="Expand table" aria-expanded="false" @pointerdown.stop @click.stop="toggle()">＋</button>
                            </header>
                            <p class="rel-compact-counts"><span x-text="node.data.columns.length"></span> columns · <span x-text="node.data.foreignKeyCount"></span> foreign keys</p>
                        </article>
                    </template>
                    <template x-if="mode === 'keys'">
                        <article class="rel-node rel-node-keys">
                            <header class="rel-node-head"><div class="rel-node-title"><span>table · keys only</span><strong x-text="node.data.name"></strong></div>
                                <button type="button" class="rel-view-toggle nodrag" aria-label="Expand table" aria-expanded="false" @pointerdown.stop @click.stop="toggle()">＋</button></header>
                            <div class="rel-columns"><template x-for="column in columns" :key="column.id">
                                <div class="rel-key-row relative" :data-board-table="node.id" :data-board-column="column.id">
                                    <div class="rel-col-handle rel-col-handle-left" x-flow-handle:source.left="'col-' + column.id + '-left'"></div>
                                    <div class="rel-col-handle rel-col-handle-left" x-flow-handle:target.left="'col-' + column.id + '-left'"></div>
                                    <div class="rel-col-handle rel-col-handle-right" x-flow-handle:source.right="'col-' + column.id + '-right'"></div>
                                    <div class="rel-col-handle rel-col-handle-right" x-flow-handle:target.right="'col-' + column.id + '-right'"></div>
                                    <span class="rel-key" x-text="column.key || 'UQ'"></span><span x-text="column.name"></span><small x-text="column.type"></small>
                                </div>
                            </template></div>
                        </article>
                    </template>
                    <template x-if="detailsVisible && mode === 'full'">
                    <article class="rel-node">
                        <header class="rel-node-head">
                            <div class="rel-node-title nodrag">
                                <span x-text="node.data.editable ? 'table' : (node.data.kind === 'associative' ? 'associative table' : (node.data.kind === 'multivalued' ? 'multivalued attribute' : 'relationship'))"></span>
                                @if ($sourceDiagramId === null)
                                    <input class="rel-inline-input rel-table-name" :value="node.data.name" maxlength="80" required aria-label="Table name" @pointerdown.stop @click.stop @keydown.stop @change="const input = $event.target; $wire.renameTable(node.id, input.value).then(() => input.value = node.data.name)">
                                @else
                                    <strong x-text="node.data.name"></strong>
                                @endif
                            </div>
                            <button type="button" class="rel-view-toggle nodrag" aria-label="Collapse table" aria-expanded="true" @pointerdown.stop @click.stop="toggle()">−</button>
                            @if ($sourceDiagramId === null)
                                <button type="button" class="rel-inline-action nodrag" aria-label="Remove table" @pointerdown.stop @click.stop="if (confirm('Remove the table, its columns and relationships?')) $wire.deleteSelection([node.id])">✕</button>
                            @endif
                        </header>
                        <template x-for="(key, index) in (node.data.uniqueKeys ?? []).filter(key => key.length > 1)" :key="'uq-' + index">
                            <div class="px-3 text-xs text-amber-300 truncate" style="height: 24px; line-height: 24px"
                                :title="'Unicidade composta: ' + key.join(', ')" x-text="'UNIQUE (' + key.join(', ') + ')'"></div>
                        </template>
                        <div class="rel-columns">
                            <template x-for="column in node.data.columns" :key="column.id">
                                <div class="rel-column relative" :data-board-table="node.id" :data-board-column="column.id" x-data="{
                                    enumEditorOpen: false,
                                    enumDraft: '',
                                    addEnumValue() {
                                        const value = this.enumDraft.trim();
                                        const values = [...(column.enumValues ?? [])];
                                        if (!value || values.includes(value)) return;
                                        values.push(value);
                                        column.enumValues = values;
                                        this.enumDraft = '';
                                        $wire.updateColumnEnumValues(node.id, column.id, values);
                                    },
                                    removeEnumValue(index) {
                                        const values = (column.enumValues ?? []).filter((_, valueIndex) => valueIndex !== index);
                                        column.enumValues = values;
                                        $wire.updateColumnEnumValues(node.id, column.id, values);
                                    },
                                }">
                                    <div class="rel-col-handle rel-col-handle-top" aria-hidden="true" x-flow-handle:source.top="'col-' + column.id + '-top'"></div>
                                    <div class="rel-col-handle rel-col-handle-top" aria-hidden="true" x-flow-handle:target.top="'col-' + column.id + '-top'"></div>
                                    <div class="rel-col-handle rel-col-handle-right" aria-hidden="true" x-flow-handle:source.right="'col-' + column.id + '-right'"></div>
                                    <div class="rel-col-handle rel-col-handle-right" aria-hidden="true" x-flow-handle:target.right="'col-' + column.id + '-right'"></div>
                                    <div class="rel-col-handle rel-col-handle-bottom" aria-hidden="true" x-flow-handle:source.bottom="'col-' + column.id + '-bottom'"></div>
                                    <div class="rel-col-handle rel-col-handle-bottom" aria-hidden="true" x-flow-handle:target.bottom="'col-' + column.id + '-bottom'"></div>
                                    <div class="rel-col-handle rel-col-handle-left" aria-hidden="true" x-flow-handle:source.left="'col-' + column.id + '-left'"></div>
                                    <div class="rel-col-handle rel-col-handle-left" aria-hidden="true" x-flow-handle:target.left="'col-' + column.id + '-left'"></div>
                                    @if ($sourceDiagramId === null)
                                        <select class="rel-key-control nodrag" :value="column.key.includes('PK') ? 'PK' : (column.key.includes('UQ') ? 'UQ' : '')" :title="column.key || 'No key'" aria-label="Column key"
                                            @pointerdown.stop @click.stop @change="const input = $event.target; $wire.setColumnKey(node.id, column.id, input.value).then(() => input.value = column.key.includes('PK') ? 'PK' : (column.key.includes('UQ') ? 'UQ' : ''))">
                                            <option value="">—</option><option value="PK">PK</option><option value="UQ">UQ</option>
                                        </select>
                                        <div class="rel-name-editor nodrag">
                                            <input class="rel-inline-input" :value="column.name" maxlength="80" aria-label="Column name" @pointerdown.stop @click.stop @keydown.stop @change="const input = $event.target; $wire.renameColumn(node.id, column.id, input.value).then(() => input.value = column.name)">
                                            <button type="button" class="rel-inline-action" aria-label="Remove column" @pointerdown.stop @click.stop="if (confirm('Remove this column and its relationships?')) $wire.deleteColumn(node.id, column.id)">×</button>
                                            <small x-show="column.key.includes('FK')" title="Foreign key configured in Relationships">FK</small>
                                        </div>
                                    @else
                                        <span class="rel-key" :class="{ 'is-pk': column.key.includes('PK'), 'is-fk': column.key.includes('FK') }" x-text="column.key || '—'"></span>
                                        <span class="rel-column-name nodrag" x-text="column.name"></span>
                                    @endif
                                    <div class="rel-column-definition nodrag">
                                        <select class="rel-column-type"
                                            @pointerdown.stop @click.stop
                                            @change="column.type = $event.target.value; if (typeKind(column.type) === 'length') column.length ??= (['char', 'nchar', 'binary'].includes(column.type) ? 1 : 255); if (typeKind(column.type) === 'decimal') { column.precision ??= 10; column.scale ??= 2; } enumEditorOpen = column.type === 'enum'; $wire.updateColumnType(node.id, column.id, column.type)"
                                            :title="catalog[dialect].types[column.type]" aria-label="Column type">
                                            <template x-for="group in typeGroups" :key="dialect + group.label">
                                                <optgroup :label="group.label" x-show="group.types.some(type => type in catalog[dialect].types)">
                                                    <template x-for="type in group.types.filter(type => type in catalog[dialect].types)" :key="dialect + type">
                                                        <option :value="type" :selected="type === column.type" x-text="catalog[dialect].types[type]"></option>
                                                    </template>
                                                </optgroup>
                                            </template>
                                        </select>

                                        <button x-show="column.type === 'enum'" x-cloak type="button" class="rel-enum-toggle"
                                            @pointerdown.stop @click.stop="enumEditorOpen = !enumEditorOpen"
                                            :aria-expanded="enumEditorOpen.toString()"
                                            title="Edit allowed values">
                                            <span x-text="enumEditorOpen ? '−' : '+'"></span>
                                            <span>values</span>
                                            <small x-text="(column.enumValues ?? []).length"></small>
                                        </button>

                                        <input x-show="column.type === 'custom'" type="text"
                                            placeholder="ex: GEOMETRY"
                                            x-model="column.customType"
                                            @pointerdown.stop @click.stop @keydown.enter.stop.prevent="$event.target.blur()"
                                            @input.debounce.350ms="$wire.updateColumnCustomType(node.id, column.id, column.customType ?? '')"
                                            @change="$wire.updateColumnCustomType(node.id, column.id, column.customType ?? '')"
                                            aria-label="Custom type" title="Enter a SQL type (e.g. GEOMETRY, MONEY, VARCHAR(20))">

                                        <input x-show="typeKind(column.type) === 'length'" class="rel-size-input" type="number" min="1" step="1" inputmode="numeric"
                                            :max="catalog[dialect].limits[column.type]"
                                            x-model.number="column.length"
                                            @pointerdown.stop @click.stop @change="if ($event.target.validity.valid) $wire.updateColumnSize(node.id, column.id, $event.target.value)"
                                            aria-label="Character limit" title="Character limit">

                                        <div x-show="typeKind(column.type) === 'decimal'" class="rel-decimal-size" title="Precision and scale">
                                            <input type="number" min="1" step="1" inputmode="numeric" :max="catalog[dialect].precision" x-model.number="column.precision"
                                                @pointerdown.stop @click.stop @change="if ($event.target.validity.valid) $wire.updateColumnSize(node.id, column.id, $event.target.value, column.scale ?? 2)" aria-label="Precision" title="Precision">
                                            <span>,</span>
                                            <input type="number" min="0" step="1" inputmode="numeric" :max="Math.min(column.precision ?? 10, 30)" x-model.number="column.scale"
                                                @pointerdown.stop @click.stop @change="if ($event.target.validity.valid) $wire.updateColumnSize(node.id, column.id, column.precision ?? 10, $event.target.value)" aria-label="Scale" title="Scale">
                                        </div>
                                    </div>
                                    <div x-show="column.type === 'enum' && enumEditorOpen" x-cloak x-transition.opacity
                                        class="rel-enum-editor nodrag" @pointerdown.stop @click.stop>
                                        <label :for="'enum-value-' + column.id">
                                            Allowed values
                                            <small>add one value at a time</small>
                                        </label>
                                        <div class="rel-enum-entry">
                                            <input class="rel-enum-input" type="text"
                                                :id="'enum-value-' + column.id"
                                                x-model="enumDraft"
                                                @keydown.enter.prevent="addEnumValue()"
                                                placeholder="Ex.: pendente"
                                                aria-label="New allowed value">
                                            <button type="button" class="rel-enum-add" @click="addEnumValue()">Add</button>
                                        </div>
                                        <div class="rel-enum-list" x-show="(column.enumValues ?? []).length" x-cloak>
                                            <template x-for="(value, index) in (column.enumValues ?? [])" :key="column.id + '-' + value + '-' + index">
                                                <span class="rel-enum-value">
                                                    <span :title="JSON.stringify(value)" x-text="value === '' ? '(empty)' : value"></span>
                                                    <button type="button" @click="removeEnumValue(index)" :aria-label="'Remove ' + value" title="Remove valor">🗑</button>
                                                </span>
                                            </template>
                                        </div>
                                    </div>
                                    <button type="button" class="rel-null nodrag" :class="{ 'is-active': column.nullable }"
                                        @pointerdown.stop @click.stop="$wire.toggleColumnNullable(node.id, column.id)"
                                        :title="column.key.includes('PK') ? 'PK cannot accept NULL' : 'Toggle nullability'">NULL</button>
                                </div>
                            </template>

                        </div>
                        @if ($sourceDiagramId === null)
                            <form class="rel-add-column nodrag" x-data="{ name: '' }" @pointerdown.stop @click.stop @keydown.stop
                                @submit.prevent="$wire.addColumn(node.id, name).then(() => name = '')">
                                <input x-model="name" required maxlength="80" placeholder="New column" aria-label="New column name">
                                <button type="submit" aria-label="Add column">+</button>
                            </form>
                        @endif
                    </article>
                    </template>
                    <article x-show="!detailsVisible && mode === 'full'" class="rel-node rel-node-placeholder"
                        :style="{ height: estimatedHeight + 'px' }">
                        <header class="rel-node-head"><strong x-text="node.data.name"></strong></header>
                        <p class="p-4 text-sm text-slate-400"><span x-text="node.data.columns.length"></span> columns · Zoom in to edit</p>
                    </article>
                    <template x-if="(node.data.relatedTables ?? []).length">
                        <div x-data="erdRelatedTables" class="rel-related-tables nodrag" @pointerdown.stop @click.stop @keydown.stop>
                            <button type="button" class="rel-related-toggle" @click="open = !open" :aria-expanded="String(open)" :aria-label="'Reveal related tables for ' + node.data.name">
                                <span aria-hidden="true">↗</span> <span x-text="node.data.relatedTables.length"></span> related <span class="rel-related-hint">not shown</span>
                            </button>
                            <div x-show="open" x-cloak class="rel-related-menu" @click.outside="open = false">
                                <p>Click or drag a connector to reveal</p>
                                <template x-for="related in node.data.relatedTables" :key="related.id">
                                    <button type="button" :disabled="loading !== null" :aria-label="'Reveal ' + related.name" :data-related-table="related.id"
                                        @pointerdown="start($event, related)" @pointermove="move($event)" @pointerup="finish($event)" @pointercancel="drag = null" @click="click(related.id)">
                                        <span class="rel-pending-connector" aria-hidden="true">↗</span><span x-text="related.name"></span><small x-text="loading === related.id ? 'Loading…' : related.relationships + ' links'"></small>
                                    </button>
                                </template>
                            </div>
                            <div x-show="drag?.moved" class="rel-related-ghost" :style="ghostStyle" aria-hidden="true"><span>↗</span><strong x-text="drag?.table.name"></strong><small>Release to reveal</small></div>
                        </div>
                    </template>
                    </div>
                </x-slot:node>

                <div x-data="erdRelationalCanvas" hidden aria-hidden="true"></div>
                <x-erd::board-background-picker model="relational model" />
            </x-erd-flow>
        @else
            <div class="flex h-full items-center justify-center p-8 text-center">
                <div>
                    <div class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-cyan-400/10 font-bold text-cyan-300">SQL</div>
                    <button type="button" wire:click="openTablePicker" class="rel-view-toggle" @if (!$tableCatalog) hidden @endif>Choose tables</button>
                    <h2 class="mt-5 text-lg font-semibold text-white">{{ $sourceDiagramId ? 'The ER model is still empty' : 'No tables in the model' }}</h2>
                    <p class="mt-2 text-sm text-slate-500">{{ $sourceDiagramId ? 'Add entities to the conceptual model and regenerate this stage.' : 'Use New table to get started.' }}</p>
                </div>
            </div>
        @endif
    </section>
</main>
