import { refreshRelationalConnections } from './relational-connections';
import { rasterizeRelationalImage } from './export-relational-image';

// Capture a copy of the AlpineFlow DOM used by both editors.
// The full-diagram scope fits every node while preserving their relative positions.
const exporting = new WeakSet();
const EXPORT_SCALE = 2;
const MAX_EXPORT_EDGE = 8192;

export function exportImageSize(nodes) {
    const visible = nodes.filter((node) => !node.hidden);
    if (visible.length === 0) return { width: 2560, height: 1440 };

    const left = Math.min(...visible.map((node) => node.position.x));
    const top = Math.min(...visible.map((node) => node.position.y));
    const right = Math.max(...visible.map((node) => node.position.x + (node.dimensions?.width || 0)));
    const bottom = Math.max(...visible.map((node) => node.position.y + (node.dimensions?.height || 0)));

    // Render at 2x to keep text and thin lines readable. Cap the longest side
    // at 8K for reliable canvas support and reasonable image size.
    return {
        width: Math.min(MAX_EXPORT_EDGE, Math.max(2560, Math.ceil((right - left) * EXPORT_SCALE))),
        height: Math.min(MAX_EXPORT_EDGE, Math.max(1440, Math.ceil((bottom - top) * EXPORT_SCALE))),
    };
}

function download(dataUrl, filename) {
    const link = document.createElement('a');
    link.href = dataUrl;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
}

async function asJpeg(pngUrl, background) {
    const image = new Image();
    image.src = pngUrl;
    await image.decode();

    const canvas = document.createElement('canvas');
    canvas.width = image.naturalWidth;
    canvas.height = image.naturalHeight;
    const context = canvas.getContext('2d');
    if (!context) throw new Error('Could not create the JPG image.');
    context.fillStyle = background;
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(image, 0, 0);
    return canvas.toDataURL('image/jpeg', 0.95);
}

function captureLargeRelationalBoard(container, flow, options) {
    const bounds = container.getBoundingClientRect();
    const staging = document.createElement('div');
    Object.assign(staging.style, {
        position: 'fixed', left: '-100000px', top: '0',
        width: `${bounds.width}px`, height: `${bounds.height}px`,
        pointerEvents: 'none',
    });
    staging.inert = true;
    staging.setAttribute('aria-hidden', 'true');
    const copy = container.cloneNode(true);
    copy.removeAttribute('x-data');
    const sourceSelects = container.querySelectorAll('select');
    copy.querySelectorAll('select').forEach((select, index) => {
        // The image only shows the chosen value. Avoid copying every option
        // through the SVG serializer for each column's data type selector.
        const chosen = select.options[sourceSelects[index].selectedIndex];
        if (chosen) select.replaceChildren(chosen);
    });
    copy.querySelectorAll('template').forEach(template => template.remove());
    const nodes = flow.nodes;
    for (const node of copy.querySelectorAll('[data-flow-node-id]')) {
        if (!flow.getNode(node.dataset.flowNodeId)?.hidden && node.style.display === 'none') {
            node.style.removeProperty('display');
        }
    }
    const edgePaths = new Map();
    for (const group of copy.querySelectorAll('.flow-edge-svg > [data-flow-edge-id]')) {
        const id = group.dataset.flowEdgeId;
        if (flow._culledEdgeIds?.has(id)) group.parentElement.style.removeProperty('display');
        edgePaths.set(id, group.querySelector('path:nth-child(2)'));
    }

    staging.append(copy);
    // The clone is for rendering only. Do not initialize its Alpine directives.
    const mutate = window.Alpine.mutateDom;
    mutate(() => container.after(staging));
    try {
        const camera = flow._viewportLive ?? flow.viewport;
        refreshRelationalConnections(copy, {
            nodes: flow.nodes, edges: flow.edges, viewport: camera, getEdgePathElement: id => edgePaths.get(id),
        });
        return rasterizeRelationalImage(copy, nodes, edgePaths, camera, options);
    } finally {
        mutate(() => staging.remove());
    }
}

async function captureBoard(container, flow, options) {
    if (flow._cullingWasActive && container.closest('.relational-board')) {
        return captureLargeRelationalBoard(container, flow, options);
    }
    // An unbound wire: attribute makes WireFlow's serialized SVG invalid.
    const wireIgnore = container.getAttribute('wire:ignore');
    if (wireIgnore !== null) container.removeAttribute('wire:ignore');
    try {
        return await flow.toImage(options);
    } finally {
        if (wireIgnore !== null) container.setAttribute('wire:ignore', wireIgnore);
    }
}

window.exportBoardImage = async (button, format) => {
    const board = button.closest('.er-board, .relational-board');
    const container = board?.querySelector('.flow-container');
    const flow = container && window.Alpine.$data(container);

    if (!flow?.toImage) {
        window.alert('There is no diagram to export.');
        return;
    }
    if (exporting.has(container)) return;
    if (container.querySelector('[data-erd-rendering="true"]')) {
        window.alert('Wait for the diagram to finish loading before exporting.');
        return;
    }
    exporting.add(container);

    try {
        const background = getComputedStyle(container).getPropertyValue('--flow-bg-color').trim() || '#ffffff';
        const png = await captureBoard(container, flow, { scope: 'all', background, ...exportImageSize(flow.nodes) });
        const image = format === 'jpg' ? await asJpeg(png, background) : png;
        const name = (button.dataset.exportName || 'diagram')
            .normalize('NFKD').replace(/[\u0300-\u036f]/g, '')
            .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'diagram';
        download(image, `${name}-${board.classList.contains('er-board') ? 'er' : 'relational'}.${format}`);
    } catch (error) {
        console.error('Diagram export failed:', error);
        window.alert('Could not export the image. Try again.');
    } finally {
        exporting.delete(container);
    }
};
