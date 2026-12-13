/** Reveal DOM nodes between browser paints without truncating the graph store. */
export function renderNodesInBatches(getNodes, publish, {
    batchSize = 10,
    schedule = requestAnimationFrame,
    cancel = cancelAnimationFrame,
    pauseMs = 80,
    schedulePause = setTimeout,
    cancelPause = clearTimeout,
} = {}) {
    let frame;
    let pause;
    let count = 0;
    let stopped = false;
    const step = () => {
        frame = undefined;
        if (stopped) return;
        const pauseBoundary = (Math.floor(count / 10) + 1) * 10;
        count = Math.min(count + batchSize, pauseBoundary);
        if (batchSize <= 0 || count >= getNodes().length) {
            // Future additions render immediately after the initial load.
            publish(Infinity);
            return;
        }
        publish(count);
        if (count === pauseBoundary && pauseMs > 0) {
            pause = schedulePause(() => {
                pause = undefined;
                if (!stopped) frame = schedule(step);
            }, pauseMs);
        } else {
            frame = schedule(step);
        }
    };
    frame = schedule(step);
    return () => {
        stopped = true;
        if (frame !== undefined) cancel(frame);
        if (pause !== undefined) cancelPause(pause);
    };
}

/** Node shells are also virtualized on very large relational boards. The graph,
 * minimap and routing retain all nodes; ER and existing small-board behavior stay intact. */
export function visibleTableNodes(nodes, viewport, bounds, retained = new Set()) {
    if (nodes.length < 250 || !nodes[0]?.data?.viewMode) return nodes;
    const zoom = viewport.zoom || 1, buffer = 250;
    const left = (-viewport.x - buffer) / zoom, top = (-viewport.y - buffer) / zoom;
    const right = (bounds.width - viewport.x + buffer) / zoom, bottom = (bounds.height - viewport.y + buffer) / zoom;
    return nodes.filter(n => retained.has(n.id) || n.position.x <= right && n.position.y <= bottom
        && n.position.x + (n.dimensions?.width || 380) >= left && n.position.y + (n.dimensions?.height || 96) >= top);
}

if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', () => {
        window.Alpine.data('erdRenderBatches', () => ({
            visibleCount: 0,
            stopRendering: null,
            camera: null,
            stopCamera: null,
            get visibleNodes() {
                const nodes = this.nodes.slice(0, this.visibleCount);
                if (this.nodes.length < 250 || !this.nodes[0]?.data?.viewMode) return nodes;
                const container = this.$el.closest('.flow-container');
                const retained = new Set(this.$flow._draggingNodeIds ?? []);
                const focused = document.activeElement?.closest('[data-flow-node-id]')?.dataset.flowNodeId;
                if (focused) retained.add(focused);
                // Apply the threshold to the full graph, including early render batches.
                const all = visibleTableNodes(this.nodes, this.camera ?? this.viewport,
                    { width: container.clientWidth, height: container.clientHeight }, retained);
                const revealed = new Set(nodes.map(n => n.id));
                return all.filter(n => revealed.has(n.id));
            },
            get rendering() { return this.visibleCount < this.nodes.length; },
            init() {
                const batchSize = Math.max(0, Number(this.$el.dataset.erdBatchSize) || 0);
                if (this.nodes.length >= 250 && this.nodes[0]?.data?.viewMode) {
                    const container = this.$el.closest('.flow-container');
                    const update = () => { this.camera = { ...(this.$flow._viewportLive ?? this.viewport) }; };
                    container.addEventListener('flow-viewport-change', update);
                    this.stopCamera = () => container.removeEventListener('flow-viewport-change', update);
                }
                this.stopRendering = renderNodesInBatches(() => this.nodes, count => {
                    this.visibleCount = count;
                    if (count === Infinity) this.$nextTick(() => {
                        const flow = this.$flow;
                        if (flow?._config?.cullingAutoThreshold && flow.nodes.length >= flow._config.cullingAutoThreshold) {
                            flow.setViewport({ ...flow.viewport });
                        }
                        this.$el.dispatchEvent(new CustomEvent('erd-render-complete', { bubbles: true }));
                    });
                }, { batchSize });
            },
            destroy() { this.stopRendering?.(); this.stopCamera?.(); },
        }));
    });
}
