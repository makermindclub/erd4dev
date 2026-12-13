import { getSmoothStepPath } from '../../../vendor/getartisanflow/wireflow/dist/alpineflow.bundle.esm.js';
import { relationalSelfLoopPath } from './relational-self-loop.js';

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

export function refreshRelationalConnections(container, flow, nodeId = null, edgeIds = null) {
    const viewport = flow._viewportLive ?? flow.viewport;
    const canvas = container.getBoundingClientRect();
    const edges = edgeIds === null
        ? flow.edges
        : [...edgeIds].map(id => flow.getEdge(id)).filter(Boolean);
    const updates = [];
    for (const edge of edges) {
        if (edge.type !== 'relational-self-loop' && edge.type !== 'smoothstep') continue;
        if (nodeId !== null && edge.source !== nodeId && edge.target !== nodeId) continue;

        const source = handlePoint(container, edge.source, edge.sourceHandle, viewport, canvas);
        const target = handlePoint(container, edge.target, edge.targetHandle, viewport, canvas);
        if (!source || !target) continue;

        // Keep the arrowhead outside the target row, as WireFlow does for markers.
        const markerOffset = edge.markerEnd ? 6 : 0;
        const direction = target.position === 'right' ? 1 : -1;
        const endpoints = {
            sourceX: source.x,
            sourceY: source.y,
            sourcePosition: source.position,
            targetX: target.x + direction * markerOffset,
            targetY: target.y,
            targetPosition: target.position,
        };
        const result = edge.type === 'relational-self-loop'
            ? relationalSelfLoopPath(endpoints)
            : getSmoothStepPath(endpoints);

        const path = flow.getEdgePathElement(edge.id);
        if (!path) continue;
        const hitPath = path.parentElement?.querySelector('path:first-child');
        const label = container.querySelector(`[data-flow-edge-id="${CSS.escape(edge.id)}"].flow-edge-label:not(.flow-edge-label-start):not(.flow-edge-label-end)`);
        updates.push({ path, hitPath, label, result });
    }

    // Finish reading geometry before writing any SVG paths or label positions.
    for (const { path, hitPath, label, result } of updates) {
        if (path.getAttribute('d') !== result.path) path.setAttribute('d', result.path);
        if (hitPath && hitPath !== path && hitPath.getAttribute('d') !== result.path) {
            hitPath.setAttribute('d', result.path);
        }
        if (label) {
            const left = `${result.labelPosition.x}px`;
            const top = `${result.labelPosition.y}px`;
            if (label.style.left !== left) label.style.left = left;
            if (label.style.top !== top) label.style.top = top;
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
    const flow = window.Alpine.$data(container);
    if (!flow) return;
    const stopEdgeSync = wire?.on('erd-sync-drag-edges', ({ edges }) => applyDragEdgeGeometry(flow, edges));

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

    correctEdges(null);

    return () => {
        stopEdgeSync?.();
        observer.disconnect();
        viewportObserver.disconnect();
        clearTimeout(viewportSettleTimer);
        if (correctionFrame !== undefined) cancelAnimationFrame(correctionFrame);
    };
}
