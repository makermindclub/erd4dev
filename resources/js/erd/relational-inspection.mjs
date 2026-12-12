/** Delegated, plain-text FK inspection works for hover, focus and selection. */
export function installRelationalInspection(container) {
    if (!container) return () => {};
    const tooltip = document.createElement('div');
    tooltip.className = 'rel-relationship-tooltip'; tooltip.id = 'erd-relationship-tooltip';
    tooltip.role = 'tooltip'; tooltip.hidden = true;
    document.body.append(tooltip);
    let selected = null;
    function clear() {
        container.querySelectorAll('.rel-dependency-active').forEach(el => el.classList.remove('rel-dependency-active'));
        container.querySelectorAll('.rel-column-active').forEach(el => el.classList.remove('rel-column-active'));
    }
    function show(event) {
        const target = event.target.closest?.('[data-erd-description]');
        if (!target || !container.contains(target)) return;
        tooltip.textContent = target.getAttribute('data-erd-description');
        tooltip.hidden = false;
        target.setAttribute('aria-describedby', tooltip.id);
        const box = target.getBoundingClientRect();
        tooltip.style.left = `${Math.max(8, Math.min(event.clientX || box.left, window.innerWidth - 550))}px`;
        tooltip.style.top = `${Math.min(event.clientY || box.bottom, window.innerHeight - 160) + 16}px`;
        if (event.type === 'click' || event.type === 'focusin' || event.type === 'keydown') {
            if (event.type === 'keydown' && !['Enter', ' '].includes(event.key)) return;
            selected = target; clear();
            const id = target.closest('[data-flow-edge-id]')?.dataset.flowEdgeId;
            const flow = window.Alpine.$data(container), edge = flow.getEdge(id);
            if (!edge) return;
            for (const [nodeId, columnId] of [[edge.source, edge.data?.fromColumnId], [edge.target, edge.data?.toColumnId]]) {
                const node = container.querySelector(`[data-flow-node-id="${CSS.escape(nodeId)}"]`);
                node?.classList.add('rel-dependency-active');
                node?.querySelector(`[data-board-column="${CSS.escape(columnId ?? '')}"]`)?.classList.add('rel-column-active');
            }
        }
    }
    function hide(event) {
        if (event.type === 'keydown' && event.key !== 'Escape') return;
        if (event.type === 'keydown') { selected = null; clear(); }
        if (!selected) tooltip.hidden = true;
    }
    function canvasClick(event) {
        if (event.target.closest?.('[data-erd-description]')) return;
        selected = null; tooltip.hidden = true; clear();
    }
    for (const name of ['pointerover', 'focusin', 'click', 'keydown']) container.addEventListener(name, show);
    for (const name of ['pointerout', 'focusout', 'keydown']) container.addEventListener(name, hide);
    container.addEventListener('click', canvasClick);
    return () => {
        for (const name of ['pointerover', 'focusin', 'click', 'keydown']) container.removeEventListener(name, show);
        for (const name of ['pointerout', 'focusout', 'keydown']) container.removeEventListener(name, hide);
        container.removeEventListener('click', canvasClick); clear(); tooltip.remove();
    };
}
if (typeof window !== 'undefined') window.installRelationalInspection = installRelationalInspection;
