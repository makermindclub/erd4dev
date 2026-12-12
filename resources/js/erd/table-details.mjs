const canvases = new WeakMap();

/** Share visibility tracking; keep the complete graph in Flow, not in the DOM controls. */
export function observeTableDetails(container, element, getFlow, publish) {
    if (typeof IntersectionObserver === 'undefined') { publish(true); return () => {}; }
    let state = canvases.get(container);
    if (!state) {
        const records = new Map();
        function reconcile(record) {
            const flow = record.getFlow();
            const zoom = flow?._viewportLive?.zoom ?? flow?.viewport?.zoom ?? 1;
            const visible = record.intersecting && zoom >= 0.45;
            // Never discard an in-progress editor or a table being dragged.
            if (!visible && (record.element.contains(document.activeElement)
                || flow?._draggingNodeIds?.has(record.element.dataset.flowNodeId))) return;
            if (record.visible === visible) return;
            record.visible = visible;
            record.publish(visible);
        }
        const refresh = () => records.forEach(reconcile);
        const onBlur = () => queueMicrotask(refresh);
        let zoom;
        const onViewport = () => {
            const flow = records.values().next().value?.getFlow();
            const next = flow?._viewportLive?.zoom ?? flow?.viewport?.zoom;
            if (next === zoom) return;
            zoom = next;
            refresh();
        };
        const observer = new IntersectionObserver(entries => {
            for (const entry of entries) {
                const record = records.get(entry.target);
                if (!record) continue;
                record.intersecting = entry.isIntersecting;
                reconcile(record);
            }
        }, { root: container, rootMargin: '180px', threshold: 0 });
        container.addEventListener('flow-viewport-change', onViewport);
        container.addEventListener('flow-node-drag-end', refresh);
        container.addEventListener('focusout', onBlur);
        state = { records, observer, cleanup() {
            observer.disconnect();
            container.removeEventListener('flow-viewport-change', onViewport);
            container.removeEventListener('flow-node-drag-end', refresh);
            container.removeEventListener('focusout', onBlur);
            canvases.delete(container);
        } };
        canvases.set(container, state);
    }
    state.records.set(element, { element, getFlow, publish, intersecting: false, visible: undefined });
    state.observer.observe(element);
    return () => {
        state.observer.unobserve(element);
        state.records.delete(element);
        if (!state.records.size) state.cleanup();
    };
}

if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', () => {
        window.Alpine.data('erdTableDetails', () => ({
            detailsVisible: false,
            stopDetails: null,
            init() {
                if (this.$flow.nodes.length < 40) { this.detailsVisible = true; return; }
                this.stopDetails = observeTableDetails(this.$el.closest('.flow-container'),
                    this.$el.closest('[data-flow-node-id]'), () => this.$flow,
                    visible => { this.detailsVisible = visible; });
            },
            destroy() { this.stopDetails?.(); },
        }));
    });
}
