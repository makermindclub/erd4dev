import { routeOrthogonal, offsetEndpoint, segmentBlocked, NORMALS } from './orthogonal-router.mjs';
import { installRelationalInspection } from './relational-inspection.mjs';
import { parallelGroups, visibleColumns } from './table-view.mjs';

const plans = new WeakMap();
const raw = value => typeof window === 'undefined' ? value : window.Alpine.raw(value);
const rectFor = node => ({ id: node.id, left: node.position.x, top: node.position.y,
    right: node.position.x + (node.dimensions?.width || 380), bottom: node.position.y + (node.dimensions?.height || 96) });
const pointFor = (rect, side, fraction = .5) => ({
    x: side === 'left' ? rect.left : side === 'right' ? rect.right : rect.left + (rect.right - rect.left) * fraction,
    y: side === 'top' ? rect.top : side === 'bottom' ? rect.bottom : rect.top + (rect.bottom - rect.top) * fraction,
    position: side,
});

function viewState(container) {
    const root = container.closest?.('.relational-board');
    return root && typeof window !== 'undefined' ? raw(window.Alpine.$data(root).viewState) : {};
}

export function relationalEdgeLabel(edge, members = [edge], state = {}) {
    const cardinality = edge.data?.displayCardinality ?? edge.data?.cardinality ?? edge.label ?? '';
    const grouped = state.groupParallelRelationships && members.length > 1;
    if (grouped) return `${cardinality} ×${members.length}`;
    let names = '';
    if (state.showColumnNamesOnEdges && edge.source !== edge.target) {
        const sources = [...new Set((grouped ? members : [edge]).map(e => e.data?.fromColumn).filter(Boolean))];
        const targets = [...new Set((grouped ? members : [edge]).map(e => e.data?.toColumn).filter(Boolean))];
        names = sources.length ? `${sources.join(', ')} → ${targets.join(', ')}` : '';
    }
    return [cardinality, names].filter(Boolean).join(' · ');
}

function chooseSides(a, b, modes, obstacles, pressure) {
    // Pick once per table pair, so parallel references share a coherent corridor.
    // Stacked column rows use the same outside border at both ends.
    const horizontalGap = Math.max(b.left - a.right, a.left - b.right);
    if (horizontalGap >= 100) return b.left >= a.right ? ['right', 'left'] : ['left', 'right'];
    if (modes.every(m => m === 'compact') && (b.top - a.bottom >= 100 || a.top - b.bottom >= 100)) {
        return b.top >= a.bottom ? ['bottom', 'top'] : ['top', 'bottom'];
    }
    let best = ['left', 'left'], cost = Infinity;
    for (const side of ['left', 'right']) {
        const source = offsetEndpoint(pointFor(a, side), 64);
        const target = offsetEndpoint(pointFor(b, side), 64);
        const x = side === 'left' ? Math.min(source.x, target.x) : Math.max(source.x, target.x);
        const points = [source, { x, y: source.y }, { x, y: target.y }, target];
        const score = Math.abs(source.x - x) + Math.abs(target.x - x) + pressure(side) * 80
            + points.reduce((n, p, i) => n + (i && segmentBlocked(points[i - 1], p, obstacles) ? 10000 : 0), 0);
        if (score < cost) { best = [side, side]; cost = score; }
    }
    return best;
}

function rowOffset(node, columnId, mode) {
    const measured = node._erdColumnGeometry?.mode === mode ? node._erdColumnGeometry.offsets[columnId] : undefined;
    if (Number.isFinite(measured)) return measured;
    const columns = visibleColumns(node.data, mode), index = columns.findIndex(c => c.id === columnId);
    return 68 + (mode === 'full' ? 24 * (node.data.uniqueKeys ?? []).filter(k => k.length > 1).length : 0)
        + columns.slice(0, index).reduce((n, c) => n + 44 + (mode === 'full' && c.type === 'enum' ? 34 : 0), 0) + 22;
}

function labelPosition(route, text, source, target, rectangles, occupied) {
    const clear = box => [...rectangles.values(), ...occupied].every(r => box.right + 6 <= r.left || box.left - 6 >= r.right
        || box.bottom + 6 <= r.top || box.top - 6 >= r.bottom);
    const candidatesFor = width => {
        const candidates = [];
        for (let i = 1; i < route.points.length; i++) {
            const a = route.points[i - 1], b = route.points[i];
            const length = Math.abs(a.x - b.x) + Math.abs(a.y - b.y);
            if (length < 24) continue;
            const x = (a.x + b.x) / 2, y = (a.y + b.y) / 2;
            if (a.x === b.x) {
                const outward = x < (source.left + source.right + target.left + target.right) / 4 ? -1 : 1;
                for (const side of [outward, -outward, 0]) for (const offset of [0, -22, 22]) {
                    candidates.push({ x: x + side * (width / 2 + 10), y: y + offset, score: length - Math.abs(offset) - (side === 0 ? 40 : 0) });
                }
            } else {
                for (const offset of [0, -18, 18]) candidates.push({ x, y: y + offset,
                    score: length + (length >= width + 20 ? 100 : -100) - Math.abs(offset) });
            }
        }
        return candidates.sort((a, b) => b.score - a.score);
    };
    // Prefer a short caption over letting optional column names cover a table.
    for (const caption of [...new Set([text, text.split(' · ')[0]])]) {
        const width = Math.min(180, caption.length * 5.8 + 14);
        for (const p of candidatesFor(width)) {
            const box = { left: p.x - width / 2, right: p.x + width / 2, top: p.y - 10, bottom: p.y + 10 };
            if (!clear(box)) continue;
            occupied.push(box);
            return { x: p.x, y: p.y, text: caption };
        }
    }
    const width = 50, x = Math.max(...[...rectangles.values()].map(r => r.right)) + width + 20;
    return { x, y: route.labelPosition.y, text: text.split(' · ')[0] };
}

function planFor(container, flow) {
    const nodes = (raw(flow.nodes) ?? []).filter(n => !n.hidden), edges = raw(flow.edges), state = viewState(container);
    const signature = nodes.map(n => [n.id, n.position.x, n.position.y, n.dimensions?.width, n.dimensions?.height,
        n.data.effectiveMode ?? n.data.viewMode, JSON.stringify(n._erdColumnGeometry ?? {})].join(':')).join('|')
        + edges.map(e => [e.id, e.source, e.target, e.data?.fromColumnId, e.data?.toColumnId,
            e.data?.fromColumn, e.data?.toColumn, e.data?.cardinality, e.data?.optional, e.data?.sourceCard, e.data?.targetCard, e.data?.description].join(':')).join('|')
        + [state.groupParallelRelationships, state.showColumnNamesOnEdges].join(':');
    const previous = plans.get(flow);
    if (previous?.signature === signature) return previous;
    const byId = new Map(nodes.map(n => [n.id, n])), rectangles = new Map(nodes.map(n => [n.id, rectFor(n)]));
    const obstacles = [...rectangles.values()].map(r => ({ ...r, left: r.left - 16, right: r.right + 16, top: r.top - 16, bottom: r.bottom + 16 }));
    const groups = parallelGroups(edges), sorted = [...edges].sort((a, b) => a.id.localeCompare(b.id));
    const records = new Map(), ports = new Map(), pairs = new Map(), lanes = new Map();
    const neighbors = new Map(nodes.map(n => [n.id, new Set()]));
    for (const edge of edges) if (edge.source !== edge.target) {
        neighbors.get(edge.source)?.add(edge.target); neighbors.get(edge.target)?.add(edge.source);
    }
    const sidePressure = (a, b, side) => [a, b].reduce((score, id, i) => {
        const rect = rectangles.get(id), other = i ? a : b;
        for (const peer of neighbors.get(id) ?? []) {
            if (peer === other || !rectangles.has(peer)) continue;
            const neighbor = rectangles.get(peer);
            if ((neighbor.left + neighbor.right < rect.left + rect.right) === (side === 'left')) score++;
        }
        return score;
    }, 0);
    for (const edge of sorted) {
        const a = byId.get(edge.source), b = byId.get(edge.target);
        if (!a || !b || !edge.data) continue;
        const members = groups.get(edge.id) ?? [edge];
        const hidden = Boolean(state.groupParallelRelationships && members[0].id !== edge.id);
        const record = { edge, members, hidden, text: relationalEdgeLabel(edge, members, state) };
        records.set(edge.id, record);
        if (hidden) continue;
        const sourceMode = a.data.effectiveMode ?? a.data.viewMode ?? 'compact';
        const targetMode = b.data.effectiveMode ?? b.data.viewMode ?? 'compact';
        const pair = [edge.source, edge.target].sort().join('|'), reverse = edge.source > edge.target;
        let sides;
        if (edge.source === edge.target) {
            const side = edge.sourceHandle?.endsWith('left') ? 'left' : 'right'; sides = [side, side];
        } else if (pairs.has(pair)) sides = reverse ? [...pairs.get(pair)].reverse() : pairs.get(pair);
        else {
            sides = chooseSides(rectangles.get(edge.source), rectangles.get(edge.target), [sourceMode, targetMode], obstacles, side => sidePressure(edge.source, edge.target, side));
            pairs.set(pair, reverse ? [...sides].reverse() : sides);
        }
        record.lane = lanes.get(pair) ?? 0; lanes.set(pair, record.lane + 1);
        record.endpoints = ['source', 'target'].map((end, index) => {
            const node = byId.get(edge[end]), mode = index ? targetMode : sourceMode, side = sides[index];
            const columnId = edge.data[index ? 'toColumnId' : 'fromColumnId'];
            const visible = visibleColumns(node.data, mode).some(c => c.id === columnId);
            const endpoint = { node, mode, side, columnId, visible };
            const key = node.id + ':' + side;
            if (!ports.has(key)) ports.set(key, []);
            ports.get(key).push(endpoint);
            return endpoint;
        });
    }
    for (const endpoints of ports.values()) {
        endpoints.forEach((p, i) => { p.fraction = endpoints.length === 1 ? .5 : i / (endpoints.length - 1); });
        const rows = new Map();
        for (const p of endpoints.filter(p => p.visible)) {
            if (!rows.has(p.columnId)) rows.set(p.columnId, []);
            rows.get(p.columnId).push(p);
        }
        for (const row of rows.values()) row.forEach((p, i) => { p.rowSpread = (i - (row.length - 1) / 2) * Math.min(12, 24 / Math.max(1, row.length - 1)); });
    }
    const routes = new Map(), labelBoxes = [];
    for (const record of records.values()) {
        if (record.hidden) continue;
        const points = record.endpoints.map(p => {
            const r = rectangles.get(p.node.id);
            if (p.visible) return { x: p.side === 'left' ? r.left : r.right, y: r.top + rowOffset(p.node, p.columnId, p.mode) + (p.rowSpread ?? 0), position: p.side };
            const length = ['left', 'right'].includes(p.side) ? r.bottom - r.top : r.right - r.left;
            return pointFor(r, p.side, (20 + p.fraction * Math.max(0, length - 40)) / length);
        });
        const [source, target] = points;
        if (record.edge.source === record.edge.target && source.x === target.x && source.y === target.y) { source.y -= 12; target.y += 12; }
        const end = offsetEndpoint(target, record.edge.markerEnd ? 6 : 0);
        const route = routeOrthogonal({ sourceX: source.x, sourceY: source.y, sourcePosition: source.position,
            targetX: end.x, targetY: end.y, targetPosition: end.position }, obstacles, record.lane);
        const label = labelPosition(route, record.text, rectangles.get(record.edge.source), rectangles.get(record.edge.target), rectangles, labelBoxes);
        route.labelPosition = { x: label.x, y: label.y }; record.text = label.text;
        record.route = route; routes.set(record.edge.id, route);
    }
    for (const record of records.values()) if (record.hidden) {
        record.route = routes.get(record.members[0].id); routes.set(record.edge.id, record.route);
    }
    const plan = { signature, records, routes };
    plans.set(flow, plan); raw(flow)._erdRoutes = routes;
    return plan;
}

function handlePoint(container, nodeId, handleId, viewport, canvas) {
    const node = container.querySelector(`[data-flow-node-id="${CSS.escape(nodeId)}"]`);
    const handle = node?.querySelector(`[data-flow-handle-id="${CSS.escape(handleId)}"]`);
    if (!handle) return null;
    const bounds = handle.getBoundingClientRect();
    if (!bounds.width || !bounds.height) return null;
    return { x: (bounds.left + bounds.width / 2 - canvas.left - viewport.x) / viewport.zoom,
        y: (bounds.top + bounds.height / 2 - canvas.top - viewport.y) / viewport.zoom, position: handle.dataset.flowHandlePosition };
}

function setAttribute(element, name, value) {
    if (element && element.getAttribute(name) !== value) element.setAttribute(name, value);
}

function labelLayer(container, plan) {
    const viewport = container.querySelector('.flow-viewport');
    if (!viewport?.ownerDocument) return null;
    let layer = viewport.querySelector('.erd-relational-labels');
    if (!layer) {
        layer = viewport.ownerDocument.createElement('div');
        layer.className = 'erd-relational-labels'; viewport.append(layer);
    }
    for (const label of layer.querySelectorAll('[data-erd-edge-label]')) {
        const record = plan.records.get(label.dataset.erdEdgeLabel);
        if (!record || record.hidden) label.remove();
    }
    return layer;
}

export function refreshRelationalConnections(container, flow, nodeId = null, edgeIds = null) {
    const plan = planFor(container, flow), viewport = flow._viewportLive ?? flow.viewport;
    const layer = labelLayer(container, plan);
    const edges = edgeIds === null ? flow.edges : [...edgeIds].map(id => flow.getEdge(id)).filter(Boolean);
    for (const edge of edges) {
        if (nodeId !== null && edge.source !== nodeId && edge.target !== nodeId) continue;
        const record = plan.records.get(edge.id);
        let result = record?.route;
        if (!result && !edge.data) {
            const canvas = container.getBoundingClientRect(), a = handlePoint(container, edge.source, edge.sourceHandle, viewport, canvas), b = handlePoint(container, edge.target, edge.targetHandle, viewport, canvas);
            if (a && b) result = routeOrthogonal({ sourceX: a.x, sourceY: a.y, sourcePosition: a.position,
                targetX: b.x, targetY: b.y, targetPosition: b.position });
        }
        if (!result) continue;
        const path = flow.getEdgePathElement(edge.id);
        if (!path) continue;
        const hit = path.parentElement?.querySelector('path:first-child');
        const svg = path.closest?.('svg');
        if (svg) svg.style.visibility = record?.hidden ? 'hidden' : '';
        setAttribute(path, 'd', result.path); if (hit !== path) setAttribute(hit, 'd', result.path);
        if (!record) continue;
        const descriptions = (viewState(container).groupParallelRelationships ? record.members : [edge]).map(e => e.data?.description ?? e.id);
        const description = [...new Set(descriptions)].join('\n');
        setAttribute(path, 'data-erd-description', description);
        setAttribute(hit, 'tabindex', record.hidden ? '-1' : '0'); setAttribute(hit, 'role', 'button');
        setAttribute(hit, 'aria-label', description); setAttribute(hit, 'data-erd-description', description);
        // Assign only when presentation changes, never in a path-generation callback.
        if (edge.label !== record.text) edge.label = record.text;
        if (!record.hidden && layer) {
            let label = layer.querySelector(`[data-erd-edge-label="${CSS.escape(edge.id)}"]`);
            if (!label) {
                label = layer.ownerDocument.createElement('div'); label.className = 'erd-relational-label';
                label.dataset.erdEdgeLabel = edge.id; label.dataset.flowEdgeId = edge.id;
                label.tabIndex = 0; label.setAttribute('role', 'button'); layer.append(label);
            }
            if (label.textContent !== record.text) label.textContent = record.text;
            const left = `${result.labelPosition.x}px`, top = `${result.labelPosition.y}px`;
            if (label.style.left !== left) label.style.left = left;
            if (label.style.top !== top) label.style.top = top;
            setAttribute(label, 'data-erd-description', description); setAttribute(label, 'aria-label', description);
        }
    }
}

/** Used by WireFlow's first reactive draw, with the same geometry as fast redraw. */
export function relationalEdgePath(points, edge) {
    const instances = window.Alpine.store('flow')?.instances ?? {};
    for (const flow of Object.values(instances)) {
        if (!flow._container?.closest('.relational-board') || !flow.getEdge(edge.id)) continue;
        const record = planFor(flow._container, flow).records.get(edge.id);
        if (record?.route) return record.route;
    }
    return routeOrthogonal(points);
}

export function installRelationalPathRenderer(container, flow) {
    const original = flow._refreshEdgePaths, types = flow._config.edgeTypes;
    const render = (_points, edge) => planFor(container, flow).records.get(edge.id)?.route ?? routeOrthogonal(_points);
    const previous = { ...types };
    for (const type of ['smoothstep', 'relational-self-loop', 'floating']) types[type] = render;
    // WireFlow's fast path ignores edgeTypes. Replace that entry point for this
    // canvas rather than painting a different path over it one frame later.
    flow._refreshEdgePaths = () => refreshRelationalConnections(container, flow);
    return () => {
        flow._refreshEdgePaths = original;
        for (const type of ['smoothstep', 'relational-self-loop', 'floating']) {
            if (previous[type]) types[type] = previous[type]; else delete types[type];
        }
        plans.delete(flow);
    };
}

export function applyDragEdgeGeometry(flow, edges) {
    for (const edge of edges) {
        const current = flow.getEdge(edge.id);
        if (current) Object.assign(current, edge);
    }
}

export function installRelationalConnections(container, wire = null) {
    if (!container) return;
    const scope = window.Alpine.$data(container), flow = window.Alpine.store('flow')?.get(scope._id) ?? scope;
    const stopRenderer = installRelationalPathRenderer(container, flow);
    let frame, semanticTimer;
    const root = container.closest('.relational-board');
    const refresh = () => {
        if (frame !== undefined) cancelAnimationFrame(frame);
        frame = undefined; refreshRelationalConnections(container, flow); flow._erdPendingEdgeCount = 0;
    };
    const schedule = () => {
        if (frame === undefined) { flow._erdPendingEdgeCount = flow.edges.length; frame = requestAnimationFrame(refresh); }
    };
    const onGeometry = () => { plans.delete(flow); refresh(); };
    const onView = () => { plans.delete(flow); schedule(); };
    const onViewport = () => {
        // Pan/zoom transform the same model-space path; they never change its sides.
        clearTimeout(semanticTimer);
        semanticTimer = setTimeout(() => {
            const state = window.Alpine.$data(root);
            if (!state.viewState.semanticZoom || document.activeElement?.matches('input, select, textarea')) return;
            state.semanticZoomLevel = (flow._viewportLive ?? flow.viewport).zoom;
        }, 180);
    };
    const stopSync = wire?.on('erd-sync-drag-edges', ({ edges }) => { applyDragEdgeGeometry(flow, edges); onGeometry(); });
    // Observe mounting/label lifecycle only. Native path writes are final, and
    // must not enqueue a competing correction through a MutationObserver on d.
    const observer = new MutationObserver(schedule);
    observer.observe(container, { childList: true, subtree: true });
    for (const event of ['erd-node-resized', 'flow-node-drag', 'flow-node-drag-end']) container.addEventListener(event, onGeometry);
    container.addEventListener('flow-viewport-change', onViewport); container.addEventListener('focusout', onViewport);
    root.addEventListener('erd-view-change', onView);
    refresh();
    return () => {
        stopSync?.(); stopRenderer(); observer.disconnect();
        container.querySelector('.erd-relational-labels')?.remove();
        for (const event of ['erd-node-resized', 'flow-node-drag', 'flow-node-drag-end']) container.removeEventListener(event, onGeometry);
        container.removeEventListener('flow-viewport-change', onViewport); container.removeEventListener('focusout', onViewport);
        root.removeEventListener('erd-view-change', onView);
        clearTimeout(semanticTimer); if (frame !== undefined) cancelAnimationFrame(frame);
    };
}

if (typeof document !== 'undefined') document.addEventListener('alpine:init', () => {
    window.Alpine.data('erdRelationalCanvas', () => ({
        stopConnections: null, stopInspection: null,
        init() {
            const container = this.$el.closest('.flow-container');
            this.stopConnections = installRelationalConnections(container, this.$wire);
            this.stopInspection = installRelationalInspection(container);
        },
        destroy() { this.stopConnections?.(); this.stopInspection?.(); },
    }));
});
