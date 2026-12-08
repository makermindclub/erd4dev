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

if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', () => {
        window.Alpine.data('erdRenderBatches', () => ({
            visibleCount: 0,
            stopRendering: null,
            get visibleNodes() { return this.nodes.slice(0, this.visibleCount); },
            get rendering() { return this.visibleCount < this.nodes.length; },
            init() {
                const batchSize = Math.max(0, Number(this.$el.dataset.erdBatchSize) || 0);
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
            destroy() { this.stopRendering?.(); },
        }));
    });
}
