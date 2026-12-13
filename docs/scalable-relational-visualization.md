# Scalable relational visualization — local validation

Implemented from PRD v2.0 on a local branch based on `origin/develop`.

The following user amendments take precedence over the original document:

- The relational editor uses arrows and textual cardinalities (`1:N`, `N:1`, `1:1`, etc.).
- Crow’s Foot belongs to the ER editor; its four existing symbols were reviewed and tested there.
- Visual quality and responsiveness for ordinary models take priority over supporting hundreds of tables.

## Behavior

Tables without preferences open compact. Table View provides Compact, Keys Only and Full modes, global expand/collapse, optional column labels, compatible relationship grouping and optional semantic zoom. Individual overrides take precedence; selecting a global mode clears overrides. Full mode retains existing editing controls. Keys mode includes primary, foreign, unique and referenced columns without mounting editors.

Preferences are stored under `diagram.data.visualization.tableView`, separately from tables and foreign keys. No migration is needed. SQL and structural JSON continue to include the full model. Visual actions do not refresh or rewrite cardinalities.

Relationships keep stable table and column references in `edge.data`. The geometric resolver chooses table borders or visible column handles independently. Hover, focus and selection inspect FK details; composite relationships list all pairs. Compatible groups retain individual edge/FK IDs and display an explicit relationship count. Cardinality, optionality and direction participate in compatibility checks.

The Arrange strategy is relational only; `BoardLayout` remains available unchanged to the conceptual editor. It analyzes distinct neighbors, directed incidence, loops, components and structural pivot hints. Bounded graph communities receive local hubs, topology-aware placement and two refinement passes. Real community boxes are packed without overlaps. Stable IDs/names break ties independently of input order. Actual browser dimensions are supplied to Arrange; changing a view alone does not move tables.

The router uses candidate Manhattan paths followed by bounded A* over obstacle-border coordinates. Search considers at most 32 nearby obstacle coordinate sets and 2,500 states; collision checks still use all obstacles. A finite fallback preserves the relationship when endpoints are blocked or the search budget expires. Routing avoids endpoint rectangles as well as unrelated tables. The minimum Arrange corridor is 144px plus incident traffic; terminal stubs reserve 48px, corners are clamped to adjacent segment lengths, and table ports spread over each border with congestion penalties. These constraints cover the reported crowded connection example.

Runtime connections and their cleanup belong to the canvas inside `wire:ignore`. Geometry is stored on the registered WireFlow instance, so a parent Livewire render cannot discard it. Native edge-type callbacks and the canvas fast redraw use the same cached, model-space routing plan. The relational canvas overrides WireFlow's fast redraw entry point because that entry point ignores configured custom edge types; cleanup restores it. A MutationObserver observes mounting only, never path `d` changes. Pan and zoom do not change connection sides. Measured column offsets survive server data patches on the live node. No global Arrange runs while dragging or changing zoom.

For very large relational boards (250+ nodes), only viewport shells are mounted. The complete model and minimap remain intact. Image export uses model geometry and can include unmounted tables; PNG/JPG preserve the chosen modes, paths, arrows and labels. This optimization does not alter small-board or ER mounting behavior.

ER Crow’s Foot keeps exactly-one, zero-or-one, one-or-many and zero-or-many markers. A padded 42×34 SVG viewBox includes the complete strokes without changing the anchor, proportions, theme-aware circles or model semantics.

## Validation

Commands run locally:

```sh
vendor/bin/phpunit
npm test
npm run build
php tests/layout-benchmark.php
node tests/browser/scalable-visualization-check.mjs http://127.0.0.1:18080/erd/boards/relational/1
node tests/browser/relational-geometry-check.mjs http://127.0.0.1:18080/erd/boards/relational/7
node tests/browser/large-board-check.mjs http://127.0.0.1:18080/erd/boards/relational/3
```

Browser URLs are local disposable fixtures; IDs vary between installations. Import `tests/Fixtures/scalable-visualization.sql` as SQLite to reproduce the five-table geometry scenario, and `resources/examples/clinic-er.json` for the ER marker scenario. Create rendering fixtures using `php artisan erd:seed-performance`. The command’s batched fixture path now preserves unique IDs and positions beyond the production SQL import limit; that production limit remains unchanged.

Results:

- PHP: 72 tests, 152,546 assertions.
- JavaScript: 49 tests; the new pure router/view modules have over 80% measured line coverage. PHP coverage instrumentation is not installed on this host.
- All 16 source/target handle combinations produce finite orthogonal paths and explicit terminal segments.
- The reported crowded-port case has a dedicated geometric regression test.
- Mixed modes, deterministic Arrange, keyboard inspection, persisted preferences, semantic overrides and grouping passed in Chromium through Compose.
- The compact/full obstacle fixture has seven relationships, including two self-loops: zero edge/table intersections and zero missing routes in both views.
- On the 15-table fixture, compact table area was 547,200px² versus 3,140,700px² in full mode (82.6% lower), with zero column inputs in compact mode.
- The existing 100-table editing check passed: pan to an offscreen table, rename/restore a column, zoom out/in and retain all 100 minimap entries. Nine detailed tables were mounted in the observed viewport.
- Virtual export rendered all 500 tables and 499 edges while only eight node shells were initially mounted; panning mounted the last table correctly.
- The ER clinic fixture rendered all four Crow’s Foot types with no invalid paths or browser errors.

Raw measurements are saved beside this document. Timings are single local samples, sensitive to host load, not performance guarantees. The 100-table compact rendering sample was 8.95s versus the earlier 11.00s full-view sample. Pure layout benchmarks include chains, stars, trees, cycles, communities and dense graphs at 15/50/100/200/500 nodes. New layouts had zero overlaps throughout; the old dense fixture had 5/36/170 overlaps at 15/100/500 nodes. Some full-mode layouts use more space than the old algorithm to preserve corridors. Crossings are an optimization objective, not a zero-crossing guarantee.

## Review boundaries

Heuristic communities and pivots are visual classifications, not new model constraints. A* has an explicit fallback; dense or already overlapping manually placed tables can still force imperfect paths. Image export covers the existing PNG/JPG formats. Arrange is persisted as before; it does not introduce a server-side undo history.

The branch is local and has not been merged or pushed to `develop`. User review of the local Compose environment remains the integration gate.


## Visual stability correction

The five-table screenshot scenario exposed two competing path writers and native labels being repositioned at the path midpoint on each camera update. Both paths now use one routing plan, and relational captions use a dedicated label layer. Native midpoint labels are hidden in this editor. The conceptual editor keeps its existing renderer.

Parallel references share a consistent corridor. Stacked references prefer a border that is free of connections to neighboring tables. Hidden group members no longer consume visible ports. Same-side routes simplify collinear points before rounding, removing tiny marker-offset jogs. References arriving at the same visible key row get small, bounded offsets.

Group and self-reference captions are compact (`N:1 ×2`); full names and individual references remain available through hover/focus inspection. Optional names on individual edges fall back to cardinality when necessary to avoid covering tables. Caption placement checks table and other caption bounds. Self-loop labels stay outside the loop. Export uses the same dedicated caption layer.

`tests/browser/relational-stability-check.mjs` reproduces Keys Only with grouping and column names enabled. It instruments every SVG path write across repeated pan, zoom and fast redraw, asserts zero replacement paths, checks model-space caption stability, and checks that no caption overlaps a table. Results are in `relational-stability-check.json`.

## Focused canvas and relationship inspection

Database import can browse accessible databases on an allowed configured connection, then list table names before importing. The standalone connection form offers the same table selection after testing the supplied credentials. Both paths accept an initial table subset and an optional named group. Table lists honor the Laravel-table import filter. Names and identifiers are validated against the selected database; connection credentials remain server-side or in the existing one-time form.

The full metadata snapshot is still imported once and stored on the server. This does not reduce the initial schema read. `diagram.data.visualization.canvas.tableIds` stores the visible subset (`null` or absent means all); `groups` stores named selections. The board restores its complete authoritative snapshot during hydration, then projects only selected tables and internal foreign keys into rendered nodes, Livewire properties and snapshots. The catalog contains table names, IDs and column counts. The hidden JSON modal is rendered lazily to avoid accidentally embedding every column into the initial HTML.

Incoming and outgoing references to unselected neighbors produce lightweight pending connectors. Click or drag to reveal a neighbor; only a direct neighbor of a loaded table can be revealed through that action. Expansion is idempotent, persists the selection and searches for collision-free space without moving current tables. Each revealed table exposes its own waiting neighbors. The table picker can change the subset and save/reuse named groups. Arrange affects the selected tables only. Structural edits, SQL, JSON and Blueprint generation retain the complete model; existing Laravel-table filters still apply. Revealing reads the stored schema snapshot and never needs saved database credentials.

Inspection waits 220ms before opening, tolerates 120ms gaps, and anchors the card without a pointermove listener. Moving between a relationship path and its caption retains the same inspection. Clicking pins a closeable card at the canvas corner; Escape or a canvas selection change clears it. Selection uses restrained borders and column accents rather than a strong glow. Cleanup removes timers and listeners using the registered Flow instance.

Additional validation:

```sh
node tests/browser/import-table-selection-check.mjs http://127.0.0.1:18080
node tests/browser/focused-canvas-check.mjs http://127.0.0.1:18080/erd/boards/relational/14
node tests/browser/relational-stability-check.mjs http://127.0.0.1:18080/erd/boards/relational/7
```

The focused fixture must start with `users` alone selected from `tests/Fixtures/scalable-visualization.sql`. Browser checks cover one-time import with a subset, waiting references, click and drag expansion, drag-preview coordinates, unchanged existing positions, stationary hover, pinned details, keyboard dismissal, light/dark themes, saved groups after reload and zero browser errors. Server regressions check that unloaded column metadata stays out of HTML/snapshots, edits preserve unloaded tables, visible-edge deletion targets the correct FK, complete exports remain available, and configured database names reject DSN fragments. The existing connection form and pan/zoom stability checks also passed in local Compose.

## File import selection and header notices

Relational JSON and SQL uploads now parse into an initial table picker before creating a diagram. Pasted content reaches the same step through Continue. The picker has a search, selected/total count, Select all, Select matches, Clear and an optional group name. No diagram is created until the selection is confirmed. Changing content or SQL dialect invalidates the previous selection. Unknown or empty selections are rejected. Confirming a subset preserves all tables and foreign keys in storage. Conceptual ER JSON retains its existing import flow.

Model origin, import warnings and ER drift information now live in the Info/Notices button next to Relational model. The popup closes through its close button, Escape or backdrop; keyboard focus returns to the trigger. A notice count keeps pending information discoverable without consuming canvas height. The existing regeneration confirmation remains in the popup for linked models.

`node tests/browser/file-import-selection-check.mjs http://127.0.0.1:18080` verifies automatic selection after both file uploads, empty-selection rejection, a one-table initial canvas, waiting neighbor connectors, safe warning text, popup dismissal/focus, and canvas height. SQL is exercised in the light theme and JSON in the dark theme, with no browser errors. Integration tests also cover complete-model JSON round trips and changed-file selection invalidation.
