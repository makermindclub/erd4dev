import { observeTableDetails } from './table-details.mjs';

export function effectiveMode(id, state, zoom, previous = null) {
    const override = state.overrides?.[id];
    if (['compact', 'keys', 'full'].includes(override)) return override;
    if (!state.semanticZoom) return state.defaultMode ?? 'compact';
    if (previous === 'full' && zoom >= 1.15) return 'full';
    if (previous === 'keys' && zoom >= .78 && zoom <= 1.25) return 'keys';
    if (previous === 'compact' && zoom <= .92) return 'compact';
    return zoom > 1.25 ? 'full' : zoom >= .85 ? 'keys' : 'compact';
}
export function visibleColumns(data, mode) {
    if (mode === 'compact') return [];
    if (mode === 'full') return data.columns;
    const names = new Set([...(data.primaryKey ?? []), ...(data.uniqueKeys ?? []).flat(), ...(data.relationshipColumns ?? [])]);
    return data.columns.filter(c => c.key || names.has(c.name));
}
export function parallelGroups(edges) {
    const buckets = new Map(), result = new Map();
    for (const edge of [...edges].sort((a, b) => a.id.localeCompare(b.id))) {
        const key = JSON.stringify([edge.source, edge.target, edge.markerStart?.type ?? edge.markerStart,
            edge.markerEnd?.type ?? edge.markerEnd, edge.data?.cardinality, edge.data?.optional, edge.data?.sourceCard, edge.data?.targetCard, edge.type === 'relational-self-loop']);
        if (!buckets.has(key)) buckets.set(key, []);
        buckets.get(key).push(edge);
    }
    for (const group of buckets.values()) for (const edge of group) result.set(edge.id, group);
    return result;
}
export function estimateDimensions(data, mode) {
    if (mode === 'compact') return { width: 380, height: Math.max(96, 40 + Math.max(0, Math.ceil(((data.incidentCount ?? 0) - 20) / 2) - 1) * 32) };
    const columns = visibleColumns(data, mode);
    return { width: 380, height: 74 + (mode === 'full' && data.editable ? 40 : 0)
        + (mode === 'full' ? 24 * (data.uniqueKeys ?? []).filter(k => k.length > 1).length : 0)
        + columns.reduce((sum, c) => sum + (mode === 'keys' ? 44 : 44 + (c.type === 'enum' ? 34 : 0)), 0) };
}

if (typeof document !== 'undefined') document.addEventListener('alpine:init', () => {
    window.Alpine.data('erdRelationalTable', () => ({
        detailsVisible: false, lastMode: null, resizeObserver: null, stopDetails: null, frame: null,
        get mode() {
            return effectiveMode(this.node.id, this.viewState, this.semanticZoomLevel ?? 1, this.lastMode);
        },
        get columns() { return visibleColumns(this.node.data, this.mode); },
        get estimatedHeight() { return estimateDimensions(this.node.data, this.mode).height; },
        toggle() { this.setIndividualView(this.node.id, this.mode === 'full' ? 'compact' : 'full'); },
        init() {
            if (this.$flow.nodes.length < 40) this.detailsVisible = true;
            else this.stopDetails = observeTableDetails(this.$el.closest('.flow-container'),
                this.$el.closest('[data-flow-node-id]'), () => this.$flow, value => { this.detailsVisible = value; });
            this.$watch('mode', value => { this.lastMode = value; this.measure(); });
            this.$watch('detailsVisible', () => this.measure());
            this.resizeObserver = new ResizeObserver(() => this.measure());
            this.resizeObserver.observe(this.$el);
            this.measure();
        },
        measure() {
            if (this.frame !== null) return;
            this.frame = requestAnimationFrame(() => {
                this.frame = null;
                const article = this.$el.querySelector('article:not([style*="display: none"])');
                if (!article) return;
                const mode = this.mode;
                const modeChanged = this.node.data.effectiveMode !== mode;
                this.node.data.effectiveMode = mode;
                const dimensions = { width: article.offsetWidth || 380, height: article.offsetHeight || this.estimatedHeight };
                const columnOffsets = Object.fromEntries([...(article.querySelectorAll?.('[data-board-column]') ?? [])]
                    .map(row => [row.dataset.boardColumn, row.offsetTop + row.offsetHeight / 2]));
                const offsetsChanged = JSON.stringify(columnOffsets) !== JSON.stringify(this.node._erdColumnGeometry?.mode === mode ? this.node._erdColumnGeometry.offsets : {});
                if (offsetsChanged || this.node._erdColumnGeometry?.mode !== mode) this.node._erdColumnGeometry = { mode, offsets: columnOffsets };
                const resized = dimensions.width !== this.node.dimensions?.width || dimensions.height !== this.node.dimensions?.height;
                if (resized) {
                    this.node.dimensions = dimensions;
                }
                if (resized || modeChanged || offsetsChanged) this.$dispatch('erd-node-resized', { nodeId: this.node.id, dimensions });
            });
        },
        destroy() {
            this.stopDetails?.(); this.resizeObserver?.disconnect();
            if (this.frame !== null) cancelAnimationFrame(this.frame);
        },
    }));
});
