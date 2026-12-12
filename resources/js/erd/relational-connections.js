import { routeOrthogonal, offsetEndpoint, segmentBlocked, NORMALS } from './orthogonal-router.mjs';
import { installRelationalInspection } from './relational-inspection.mjs';
import { parallelGroups, visibleColumns } from './table-view.mjs';

function handlePoint(container, nodeId, handleId, viewport, canvas) {
    const node = container.querySelector(`[data-flow-node-id="${CSS.escape(nodeId)}"]`);
    const handle = node?.querySelector(`[data-flow-handle-id="${CSS.escape(handleId)}"]`);
    if (!handle) return null;

    const bounds = handle.getBoundingClientRect();
    if (!bounds.width || !bounds.height) return null;
    const zoom = viewport.zoom || 1;

    return {
        x: (bounds.left + bounds.width / 2 - canvas.left - viewport.x) / zoom,
        y: (bounds.top + bounds.height / 2 - canvas.top - viewport.y) / zoom,
        position: handle.dataset.flowHandlePosition,
    };
}

const routingContexts = new WeakMap();

function modelRect(node) {
    return { id: node.id, left: node.position.x, top: node.position.y,
        right: node.position.x + (node.dimensions?.width || 380), bottom: node.position.y + (node.dimensions?.height || 96) };
}
function borderPoint(rect, side, fraction = .5) {
    return { x: side === 'left' ? rect.left : side === 'right' ? rect.right : rect.left + (rect.right - rect.left) * fraction,
        y: side === 'top' ? rect.top : side === 'bottom' ? rect.bottom : rect.top + (rect.bottom - rect.top) * fraction, position: side };
}
function chooseSides(source, target, obstacles, sourceMode, targetMode, usage) {
    const sides = mode => mode === 'compact' ? ['left', 'right', 'top', 'bottom'] : ['left', 'right'];
    const congestion = (rect, side) => {
        const count = usage.get(rect.id + ':' + side) ?? 0;
        const length = side === 'left' || side === 'right' ? rect.bottom - rect.top : rect.right - rect.left;
        const capacity = Math.floor((length - 40) / 32) + 1;
        return count * 24 + Math.max(0, count + 1 - capacity) * 2000;
    };
    let best = ['right', 'left'], cost = Infinity;
    for (const a of sides(sourceMode)) for (const b of sides(targetMode)) {
        const from = borderPoint(source, a), to = borderPoint(target, b);
        const start = offsetEndpoint(from, 48), end = offsetEndpoint(to, 48);
        const corner = { x: end.x, y: start.y };
        const dx = to.x - from.x, dy = to.y - from.y;
        const [ax, ay] = NORMALS[a], [bx, by] = NORMALS[b];
        const score = Math.abs(dx) + Math.abs(dy)
            + ((dx * ax + dy * ay) < 0 ? 300 : 0) + ((-dx * bx - dy * by) < 0 ? 300 : 0)
            + (segmentBlocked(start, corner, obstacles) ? 400 : 0) + (segmentBlocked(corner, end, obstacles) ? 400 : 0)
            + congestion(source, a) + congestion(target, b);
        if (score < cost) { cost = score; best = [a, b]; }
    }
    for (const [rect, side] of [[source, best[0]], [target, best[1]]]) usage.set(rect.id + ':' + side, (usage.get(rect.id + ':' + side) ?? 0) + 1);
    return best;
}

export function refreshRelationalConnections(container, flow, nodeId = null, edgeIds = null) {
    const viewport = flow._viewportLive ?? flow.viewport;
    const canvas = container.getBoundingClientRect();
    const signature = (flow.nodes ?? []).map(n => [n.id, n.position.x, n.position.y, n.dimensions?.width, n.dimensions?.height, n.data.effectiveMode ?? n.data.viewMode, n.hidden].join(':')).join('|')
        + flow.edges.map(e => [e.id, e.source, e.target, e.data?.fromColumnId, e.data?.toColumnId].join(':')).join('|');
    let context = routingContexts.get(flow);
    if (context?.signature !== signature) context = null;
    const nodes = context?.nodes ?? new Map((flow.nodes ?? []).filter(n => !n.hidden).map(n => [n.id, n]));
    const rectangles = context?.rectangles ?? new Map([...nodes].map(([id, node]) => [id, modelRect(node)]));
    const obstacles = context?.obstacles ?? [...rectangles.values()].map(r => ({ ...r, left: r.left - 16, right: r.right + 16, top: r.top - 16, bottom: r.bottom + 16 }));
    const root = container.closest?.('.relational-board');
    const state = typeof window !== 'undefined' && root ? window.Alpine.$data(root).viewState : {};
    const groups = parallelGroups(flow.edges);
    const endpoints = context?.endpoints ?? new Map(), ports = new Map(), usage = new Map();
    const sorted = [...flow.edges].sort((a, b) => a.id.localeCompare(b.id));
    for (const edge of context ? [] : sorted) {
        const source = nodes.get(edge.source), target = nodes.get(edge.target);
        if (!source || !target || !edge.data) continue;
        const sourceMode = source.data.effectiveMode ?? source.data.viewMode ?? 'compact';
        const targetMode = target.data.effectiveMode ?? target.data.viewMode ?? 'compact';
        const a = rectangles.get(edge.source), b = rectangles.get(edge.target);
        const nearby = obstacles.filter(r => r.right >= Math.min(a.left, b.left) - 100 && r.left <= Math.max(a.right, b.right) + 100
            && r.bottom >= Math.min(a.top, b.top) - 100 && r.top <= Math.max(a.bottom, b.bottom) + 100);
        const sides = edge.source === edge.target ? [edge.sourceHandle?.endsWith('left') ? 'left' : 'right', edge.targetHandle?.endsWith('left') ? 'left' : 'right']
            : chooseSides(a, b, nearby, sourceMode, targetMode, usage);
        for (const [index, end] of ['source', 'target'].entries()) {
            const id = edge[end], node = nodes.get(id), side = sides[index];
            const columnId = edge.data[end === 'source' ? 'fromColumnId' : 'toColumnId'];
            const mode = node.data.effectiveMode ?? node.data.viewMode ?? 'compact';
            const visible = visibleColumns(node.data, mode).some(c => c.id === columnId);
            const handleId = visible ? `col-${columnId}-${side}` : `table-${side}`;
            const key = id + ':' + side;
            if (!ports.has(key)) ports.set(key, []);
            const record = { edge, end, id, node, side, columnId, mode, visible, handleId };
            ports.get(key).push(record); endpoints.set(edge.id + ':' + end, record);
        }
    }
    for (const records of ports.values()) records.forEach((r, i) => { r.fraction = records.length === 1 ? .5 : i / (records.length - 1); });
    if (!context) routingContexts.set(flow, { signature, nodes, rectangles, obstacles, endpoints });
    const measured = new Map();
    function endpoint(edge, end) {
        const r = endpoints.get(edge.id + ':' + end);
        if (!r) return handlePoint(container, edge[end], edge[end + 'Handle'], viewport, canvas);
        const rect = rectangles.get(r.id);
        if (r.visible) {
            const key = r.id + ':' + r.handleId;
            if (!measured.has(key)) measured.set(key, handlePoint(container, r.id, r.handleId, viewport, canvas));
            const point = measured.get(key);
            if (point) return { ...point, x: r.side === 'left' ? rect.left : rect.right };
            // Virtualized tables still retain their row geometry in the model.
            const columns = visibleColumns(r.node.data, r.mode), index = columns.findIndex(c => c.id === r.columnId);
            const prior = columns.slice(0, index).reduce((sum, c) => sum + 44 + (r.mode === 'full' && c.type === 'enum' ? 34 : 0), 0);
            return { x: r.side === 'left' ? rect.left : rect.right,
                y: rect.top + 68 + 24 * (r.node.data.uniqueKeys ?? []).filter(k => k.length > 1).length + prior + 22, position: r.side };
        }
        // Keep 20px away from corners and fan table ports over the available edge.
        const vertical = r.side === 'left' || r.side === 'right';
        const length = vertical ? rect.bottom - rect.top : rect.right - rect.left;
        const fraction = (20 + r.fraction * Math.max(0, length - 40)) / length;
        return borderPoint(rect, r.side, fraction);
    }
    const edges = edgeIds === null ? flow.edges : [...edgeIds].map(id => flow.getEdge(id)).filter(Boolean);
    const updates = [];
    flow._erdRoutes ??= new Map();
    for (const edge of edges) {
        if (!['relational-self-loop', 'smoothstep', 'floating'].includes(edge.type)) continue;
        if (nodeId !== null && edge.source !== nodeId && edge.target !== nodeId) continue;
        let source = endpoint(edge, 'source'), target = endpoint(edge, 'target');
        if (!source || !target) continue;
        source = { ...source }; target = { ...target };
        if (edge.source === edge.target && source.x === target.x && source.y === target.y) {
            source.y -= 16; target.y += 16;
        }
        const shiftedSource = offsetEndpoint(source, edge.markerStart ? 2 : 0);
        const shiftedTarget = offsetEndpoint(target, edge.markerEnd ? 6 : 0);
        const e = { sourceX: shiftedSource.x, sourceY: shiftedSource.y, sourcePosition: source.position,
            targetX: shiftedTarget.x, targetY: shiftedTarget.y, targetPosition: target.position };
        const pair = sorted.filter(other => other.source === edge.source && other.target === edge.target);
        const lane = Math.max(0, pair.findIndex(other => other.id === edge.id));
        const result = routeOrthogonal(e, obstacles, lane);
        flow._erdRoutes.set(edge.id, result);
        const path = flow.getEdgePathElement(edge.id);
        if (!path) continue;
        const group = groups.get(edge.id) ?? [edge];
        const hidden = state?.groupParallelRelationships && group[0].id !== edge.id;
        const description = [...new Set((state?.groupParallelRelationships ? group : [edge]).map(e => e.data?.description ?? e.id))].join('\n');
        const label = container.querySelector(`[data-flow-edge-id="${CSS.escape(edge.id)}"].flow-edge-label:not(.flow-edge-label-start):not(.flow-edge-label-end)`);
        updates.push({ edge, path, hitPath: path.parentElement?.querySelector('path:first-child'), label, result, hidden, description, group });
    }
    for (const { edge, path, hitPath, label, result, hidden, description, group } of updates) {
        const svg = path.closest?.('svg');
        if (svg) svg.style.visibility = hidden ? 'hidden' : '';
        if (path.getAttribute('data-erd-description') !== description) path.setAttribute('data-erd-description', description);
        if (hitPath) {
            hitPath.setAttribute('tabindex', hidden ? '-1' : '0'); hitPath.setAttribute('role', 'button');
            hitPath.setAttribute('aria-label', description); hitPath.setAttribute('data-erd-description', description);
        }
        if (path.getAttribute('d') !== result.path) path.setAttribute('d', result.path);
        if (hitPath && hitPath !== path && hitPath.getAttribute('d') !== result.path) hitPath.setAttribute('d', result.path);
        // Flow owns label lifecycle. Changing only its text preserves paths and IDs.
        if (edge.data) {
            const name = state?.showColumnNamesOnEdges ? `${edge.data.fromColumn} → ${edge.data.toColumn}` : '';
            const counter = state?.groupParallelRelationships && group.length > 1 ? `${group.length} relationships` : '';
            const text = [edge.data.cardinalityLabel ?? edge.data.cardinality, name, counter].filter(Boolean).join(' · ');
            if (edge.label !== text) edge.label = text;
        }
        if (label) {
            label.style.visibility = hidden ? 'hidden' : '';
            label.setAttribute('data-erd-description', description);
            label.style.left = `${result.labelPosition.x}px`; label.style.top = `${result.labelPosition.y}px`;
        }
    }
}

export function applyDragEdgeGeometry(flow, edges) {
    for (const edge of edges) {
        const current = flow.getEdge(edge.id);
        if (current) Object.assign(current, edge);
    }
}

export function installRelationalConnections(container, wire = null) {
    if (!container) return;
    const scope = window.Alpine.$data(container);
    const flow = window.Alpine.store('flow')?.get(scope._id) ?? scope;
    if (!flow) return;
    const stopEdgeSync = wire?.on('erd-sync-drag-edges', ({ edges }) => { applyDragEdgeGeometry(flow, edges); enqueue(edges.map(e => e.id)); });

    const root = container.closest('.relational-board');
    let semanticTimer;
    const updateSemantic = () => {
        if (!root) return;
        const state = window.Alpine.$data(root);
        if (!state.viewState.semanticZoom || container.contains(document.activeElement) && document.activeElement.matches('input, select, textarea')) return;
        state.semanticZoomLevel = (flow._viewportLive ?? flow.viewport).zoom;
    };
    const onViewport = () => { clearTimeout(semanticTimer); semanticTimer = setTimeout(updateSemantic, 180); };
    const enqueue = ids => { for (const id of ids) deferredEdgeIds.add(id); flow._erdPendingEdgeCount = deferredEdgeIds.size; scheduleCorrections(); };
    const onGeometry = event => {
        const id = event.detail?.nodeId ?? event.detail?.node?.id;
        const node = flow.getNode(id);
        const rectangle = node && modelRect(node);
        const ids = flow.edges.filter(edge => {
            if (edge.source === id || edge.target === id) return true;
            const points = flow._erdRoutes?.get(edge.id)?.points;
            return rectangle && points?.some((point, i) => i && segmentBlocked(points[i - 1], point, [rectangle]));
        }).map(edge => edge.id);
        enqueue(ids);
    };
    const onView = event => requestAnimationFrame(() => requestAnimationFrame(() => {
        const id = event.detail?.nodeId ?? event.detail?.node?.id;
        enqueue(flow.edges.filter(e => !id || e.source === id || e.target === id).map(e => e.id));
    }));
    container.addEventListener('erd-node-resized', onGeometry);
    container.addEventListener('flow-node-drag', onGeometry);
    container.addEventListener('flow-node-drag-end', onGeometry);
    container.addEventListener('flow-viewport-change', onViewport);
    container.addEventListener('focusout', onViewport);
    root?.addEventListener('erd-view-change', onView);
    let viewportMoving = false;
    let viewportSettleTimer;
    let correctionFrame;
    const deferredEdgeIds = new Set();
    const viewport = container.querySelector('.flow-viewport');
    let transform = viewport?.style.transform;
    const viewportObserver = new MutationObserver(() => {
        if (viewport.style.transform === transform) return;
        transform = viewport.style.transform;
        viewportMoving = true;
        clearTimeout(viewportSettleTimer);
        viewportSettleTimer = setTimeout(() => {
            viewportMoving = false;
            scheduleCorrections();
        }, 100);
    });
    if (viewport) viewportObserver.observe(viewport, { attributes: true, attributeFilter: ['style'] });

    // WireFlow's fast redraw can replace the column-level path after a node
    // moves. Queue only the affected edges and wait for camera movement to stop.
    const options = { subtree: true, childList: true, attributes: true, attributeFilter: ['d'] };
    const observer = new MutationObserver(mutations => {
        const edgeIds = new Set();
        function collect(element) {
            const edge = element.closest?.('[data-flow-edge-id]');
            if (edge?.dataset.flowEdgeId) edgeIds.add(edge.dataset.flowEdgeId);
        }
        for (const mutation of mutations) {
            collect(mutation.target);
            for (const node of mutation.addedNodes) {
                collect(node);
                node.querySelectorAll?.('[data-flow-edge-id]').forEach(collect);
            }
        }
        if (edgeIds.size === 0) return;
        for (const edgeId of edgeIds) deferredEdgeIds.add(edgeId);
        scheduleCorrections();
    });

    function scheduleCorrections() {
        if (viewportMoving || correctionFrame !== undefined || !deferredEdgeIds.size) return;
        correctionFrame = requestAnimationFrame(() => {
            correctionFrame = undefined;
            if (viewportMoving) return;
            // A zoom or bulk edit can dirty many paths at once.
            const edgeIds = new Set();
            for (const id of deferredEdgeIds) {
                edgeIds.add(id);
                deferredEdgeIds.delete(id);
                if (edgeIds.size === 8) break;
            }
            correctEdges(edgeIds);
            flow._erdPendingEdgeCount = deferredEdgeIds.size;
            scheduleCorrections();
        });
    }

    function correctEdges(edgeIds) {
        // Our own path corrections must not enqueue another observer pass.
        observer.disconnect();
        try {
            refreshRelationalConnections(container, flow, null, edgeIds);
        } finally {
            observer.observe(container, options);
        }
    }

    enqueue(flow.edges.map(edge => edge.id));
    updateSemantic();

    return () => {
        stopEdgeSync?.();
        container.removeEventListener('erd-node-resized', onGeometry);
        container.removeEventListener('flow-node-drag', onGeometry);
        container.removeEventListener('flow-node-drag-end', onGeometry);
        container.removeEventListener('flow-viewport-change', onViewport);
        container.removeEventListener('focusout', onViewport);
        root?.removeEventListener('erd-view-change', onView);
        clearTimeout(semanticTimer);
        observer.disconnect();
        viewportObserver.disconnect();
        clearTimeout(viewportSettleTimer);
        if (correctionFrame !== undefined) cancelAnimationFrame(correctionFrame);
    };
}

// Own listeners inside wire:ignore so a parent Livewire render cannot detach
// routing from the canvas or reset runtime geometry stored on its Flow instance.
if (typeof document !== 'undefined') document.addEventListener('alpine:init', () => {
    window.Alpine.data('erdRelationalCanvas', () => ({
        stopConnections: null, stopInspection: null,
        init() { this.$nextTick(() => {
            const container = this.$el.closest('.flow-container');
            this.stopConnections = installRelationalConnections(container, this.$wire);
            this.stopInspection = installRelationalInspection(container);
        }); },
        destroy() { this.stopConnections?.(); this.stopInspection?.(); },
    }));
});
