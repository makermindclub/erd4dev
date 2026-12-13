/** Rasterize the full relational model without serializing its editing controls. */
export function rasterizeRelationalImage(container, nodes, edgePaths, viewport, options) {
    const tables = nodes.filter(node => !node.hidden);
    const bounds = container.querySelector('.flow-viewport').getBoundingClientRect();
    const zoom = viewport.zoom || 1;
    const elements = new Map([...container.querySelectorAll('[data-flow-node-id]')]
        .map(element => [element.dataset.flowNodeId, element]));
    const positions = tables.map(node => {
        const boundsInScreen = elements.get(node.id).getBoundingClientRect();
        return {
            node,
            x: (boundsInScreen.left - bounds.left) / zoom,
            y: (boundsInScreen.top - bounds.top) / zoom,
            width: boundsInScreen.width / zoom,
            height: boundsInScreen.height / zoom,
        };
    });
    const paths = [...edgePaths.values()].filter(path => path?.getAttribute('d')
        && path.closest('svg')?.style.display !== 'none');
    const boxes = [...positions, ...paths.map(path => path.getBBox())];
    const padding = 44;
    const left = Math.min(...boxes.map(box => box.x)) - padding;
    const top = Math.min(...boxes.map(box => box.y)) - padding;
    const width = Math.max(...boxes.map(box => box.x + box.width)) - left + padding;
    const height = Math.max(...boxes.map(box => box.y + box.height)) - top + padding;
    const scale = Math.min(2, options.width / width, options.height / height, Math.sqrt(24_000_000 / (width * height)));
    const image = document.createElement('canvas');
    image.width = Math.ceil(width * scale);
    image.height = Math.ceil(height * scale);
    const ctx = image.getContext('2d');
    if (!ctx) throw new Error('Could not create the image canvas.');

    const dark = Boolean(container.closest('.dark'));
    const surface = dark ? '#111c2d' : '#ffffff';
    const header = dark ? '#1e293b' : '#eef2ff';
    const ink = dark ? '#e2e8f0' : '#0f172a';
    const subtle = dark ? '#cbd5e1' : '#475569';
    const line = dark ? '#64748b' : '#94a3b8';
    ctx.fillStyle = options.background;
    ctx.fillRect(0, 0, image.width, image.height);
    ctx.scale(scale, scale);
    ctx.translate(-left, -top);

    for (const path of paths) {
        ctx.strokeStyle = subtle;
        ctx.lineWidth = 1.5;
        ctx.stroke(new Path2D(path.getAttribute('d')));
        if (path.hasAttribute('marker-end')) {
            const length = path.getTotalLength();
            if (!length) continue;
            const end = path.getPointAtLength(length);
            const previous = path.getPointAtLength(Math.max(0, length - 8));
            const angle = Math.atan2(end.y - previous.y, end.x - previous.x);
            ctx.beginPath();
            ctx.moveTo(end.x, end.y);
            for (const offset of [-0.47, 0.47]) {
                ctx.lineTo(end.x - 8 * Math.cos(angle + offset), end.y - 8 * Math.sin(angle + offset));
            }
            ctx.closePath();
            ctx.fillStyle = subtle;
            ctx.fill();
        }
    }

    ctx.textBaseline = 'middle';
    for (const { node, x, y, width: tableWidth, height: tableHeight } of positions) {
        const element = elements.get(node.id);
        const head = element.querySelector('.rel-node-head');
        const headerHeight = head.getBoundingClientRect().height / zoom;
        ctx.fillStyle = surface;
        ctx.fillRect(x, y, tableWidth, tableHeight);
        ctx.fillStyle = header;
        ctx.fillRect(x, y, tableWidth, headerHeight);
        ctx.strokeStyle = line;
        ctx.lineWidth = 1;
        ctx.strokeRect(x, y, tableWidth, tableHeight);
        ctx.fillStyle = ink;
        ctx.font = 'bold 15px sans-serif';
        ctx.fillText(node.data.name, x + 12, y + headerHeight / 2, tableWidth - 24);

        const columns = new Map(node.data.columns.map(column => [String(column.id), column]));
        ctx.font = '12px sans-serif';
        ctx.fillStyle = subtle;
        const compositeKeys = (node.data.uniqueKeys ?? []).filter(key => key.length > 1);
        for (const [index, key] of compositeKeys.entries()) {
            ctx.fillText(`UNIQUE (${key.join(', ')})`, x + 12,
                y + headerHeight + 24 * (index + 0.5), tableWidth - 24);
        }
        for (const row of element.querySelectorAll('[data-board-column]')) {
            const column = columns.get(row.dataset.boardColumn);
            if (!column) continue;
            const rectangle = row.getBoundingClientRect();
            const middle = (rectangle.top + rectangle.height / 2 - bounds.top) / zoom;
            const type = column.customType || row.querySelector('.rel-column-type')?.selectedOptions[0]?.textContent || column.type;
            const size = column.length ?? (column.precision ? `${column.precision},${column.scale ?? 0}` : null);
            ctx.fillStyle = subtle;
            ctx.fillText(column.key || '—', x + 12, middle, 56);
            ctx.fillStyle = ink;
            ctx.fillText(column.name, x + 72, middle, tableWidth * 0.48 - 72);
            ctx.fillStyle = subtle;
            ctx.fillText(`${type}${size ? `(${size})` : ''}${column.nullable ? ' NULL' : ''}`,
                x + tableWidth * 0.5, middle, tableWidth * 0.5 - 12);
        }
    }
    ctx.font = '12px sans-serif';
    ctx.textAlign = 'center';
    for (const label of container.querySelectorAll('.flow-edge-label')) {
        const x = Number.parseFloat(label.style.left);
        const y = Number.parseFloat(label.style.top);
        const value = label.textContent.trim();
        if (!value || !Number.isFinite(x) || !Number.isFinite(y)) continue;
        const width = ctx.measureText(value).width + 8;
        ctx.fillStyle = surface;
        ctx.fillRect(x - width / 2, y - 9, width, 18);
        ctx.fillStyle = ink;
        ctx.fillText(value, x, y);
    }
    return image.toDataURL('image/png');
}
