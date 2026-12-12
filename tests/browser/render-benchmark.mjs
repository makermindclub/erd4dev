// node tests/browser/render-benchmark.mjs URL [EXPECTED_NODE_COUNT]
// Set PLAYWRIGHT_MODULE and CHROME_BIN when Playwright/Chromium are not on PATH.
import assert from 'node:assert/strict';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const browser = await chromium.launch({
    ...(process.env.CHROME_BIN ? { executablePath: process.env.CHROME_BIN } : {}),
    args: ['--no-sandbox'],
});
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(() => {
        window.renderMetrics = { longTasks: [], frames: [], nodeCounts: [], collectNodes: true };
        new PerformanceObserver(list => {
            window.renderMetrics.longTasks.push(...list.getEntries().map(e => ({ start: e.startTime, ms: e.duration })));
        }).observe({ type: 'longtask', buffered: true });
        let previous = performance.now();
        function frame(now) {
            window.renderMetrics.frames.push({ time: now, ms: now - previous });
            if (window.renderMetrics.collectNodes) {
                window.renderMetrics.nodeCounts.push(document.querySelectorAll('[data-flow-node-id]').length);
            }
            previous = now;
            window.renderFrame = requestAnimationFrame(frame);
        }
        window.renderFrame = requestAnimationFrame(frame);
    });
    const started = Date.now();
    await page.goto(process.argv[2], { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => window.Alpine && document.querySelector('.flow-container'));
    const expected = process.argv[3] === 'auto'
        ? await page.evaluate(() => window.Alpine.$data(document.querySelector('.flow-container')).nodes.length)
        : Number(process.argv[3] || 100);
    await page.waitForFunction(count => count >= 250 ? !!document.querySelector('[data-flow-node-id]') && !document.querySelector('[data-erd-rendering=\"true\"]') : document.querySelectorAll('[data-flow-node-id]').length === count,
        expected, { timeout: 120000 });
    await page.waitForFunction(() => !document.querySelector('[data-erd-rendering="true"]'), null, { timeout: 120000 });
    const readyMs = Date.now() - started;
    await page.evaluate(() => { window.renderMetrics.collectNodes = false; });
    await page.waitForTimeout(500);
    let panMetrics = null;
    if (process.env.CHECK_PAN === '1') {
        const point = await page.evaluate(() => {
            const canvas = document.querySelector('.flow-container');
            const bounds = canvas.getBoundingClientRect();
            for (let y = Math.floor(bounds.top + 40); y < bounds.bottom - 40; y += 24) {
                for (let x = Math.floor(bounds.left + 40); x < bounds.right - 40; x += 24) {
                    const target = document.elementFromPoint(x, y);
                    if (target && canvas.contains(target)
                        && !target.closest('[data-flow-node-id], .flow-controls, .flow-minimap, button, input, select')) {
                        return { x, y };
                    }
                }
            }
            return null;
        });
        assert.ok(point, 'could not find an empty canvas point for the pan check');
        const getViewport = () => page.evaluate(() => {
            const { x, y } = window.Alpine.$data(document.querySelector('.flow-container')).viewport;
            return { x, y };
        });
        const initialViewport = await getViewport();
        const initiallyCulledNodes = await page.evaluate(() => [...document.querySelectorAll('[data-flow-node-id]')]
            .filter(node => node.style.display === 'none').length);
        await page.mouse.move(point.x, point.y);
        const start = await page.evaluate(() => performance.now());
        await page.mouse.down();
        for (let step = 1; step <= 30; step++) {
            await page.mouse.move(point.x + step * 3, point.y + step);
            await page.waitForTimeout(16);
        }
        const release = await page.evaluate(() => performance.now());
        await page.mouse.up();
        await page.waitForTimeout(500);
        assert.notDeepEqual(await getViewport(), initialViewport, 'the drag must move the canvas');
        panMetrics = await page.evaluate(({ start, release, initiallyCulledNodes }) => {
            const summarize = (from, to) => {
                const frames = window.renderMetrics.frames.filter(frame => frame.time > from && frame.time <= to)
                    .map(frame => frame.ms).sort((a, b) => a - b);
                const tasks = window.renderMetrics.longTasks.filter(task => task.start >= from && task.start < to);
                return {
                    frames: frames.length,
                    p95FrameGapMs: frames[Math.ceil(frames.length * 0.95) - 1] ?? null,
                    maxFrameGapMs: frames.at(-1) ?? null,
                    maxLongTaskMs: Math.max(0, ...tasks.map(task => task.ms)),
                };
            };
            return {
                initiallyCulledNodes,
                drag: summarize(start, release),
                afterRelease: summarize(release, performance.now()),
                culledNodes: [...document.querySelectorAll('[data-flow-node-id]')]
                    .filter(node => node.style.display === 'none').length,
            };
        }, { start, release, initiallyCulledNodes });
    }
    const metrics = await page.evaluate(() => {
        cancelAnimationFrame(window.renderFrame);
        const flow = window.Alpine.$data(document.querySelector('.flow-container'));
        return { ...window.renderMetrics,
            frames: window.renderMetrics.frames.map(frame => frame.ms),
            longTasks: window.renderMetrics.longTasks.map(task => task.ms),
            nodes: flow.nodes.length, edges: flow.edges.length,
            domNodes: document.querySelectorAll('[data-flow-node-id]').length,
            snapshots: [...document.querySelectorAll('[wire\\:snapshot]')].map(el =>
                new TextEncoder().encode(el.getAttribute('wire:snapshot')).length),
            brokenPaths: [...document.querySelectorAll('path[d]')].filter(el => /NaN|undefined/.test(el.getAttribute('d'))).length };
    });
    assert.equal(metrics.nodes, expected);
    if (expected >= 250) assert.ok(metrics.domNodes > 0 && metrics.domNodes <= expected);
    else assert.equal(metrics.domNodes, expected);
    assert.equal(metrics.brokenPaths, 0);
    assert.deepEqual(errors, []);
    let imageMetrics;
    if (process.env.CHECK_IMAGE === '1') {
        const offscreen = await page.evaluate(() => {
            const canvas = document.querySelector('.flow-container');
            const flow = window.Alpine.$data(canvas);
            const node = [...canvas.querySelectorAll('[data-flow-node-id]')]
                .find(element => element.style.display === 'none');
            if (!node) return null;
            const id = node.dataset.flowNodeId;
            const { position, dimensions } = flow.getNode(id);
            const initialViewport = { ...flow.viewport };
            flow.setCenter(position.x + dimensions.width / 2, position.y + dimensions.height / 2);
            return { id, initialViewport };
        });
        assert.ok(offscreen, 'the large board must have tables outside the visible area');
        const isHidden = id => document.querySelector(`[data-flow-node-id="${CSS.escape(id)}"]`).style.display === 'none';
        await page.waitForFunction(id => document.querySelector(`[data-flow-node-id="${CSS.escape(id)}"]`).style.display !== 'none', offscreen.id);
        await page.evaluate(viewport => window.Alpine.$data(document.querySelector('.flow-container'))
            .setViewport(viewport), offscreen.initialViewport);
        await page.waitForFunction(isHidden, offscreen.id);
        await page.evaluate(() => {
            const canvas = document.querySelector('.flow-container');
            const flow = window.Alpine.$data(canvas);
            const titles = new Set(flow.nodes.map(node => node.data.name));
            const drawn = new Set();
            let relationships = 0;
            const { fillText, stroke } = CanvasRenderingContext2D.prototype;
            CanvasRenderingContext2D.prototype.fillText = function (text, ...args) {
                if (titles.has(text)) drawn.add(text);
                return fillText.call(this, text, ...args);
            };
            CanvasRenderingContext2D.prototype.stroke = function (path) {
                if (path instanceof Path2D) relationships++;
                return stroke.apply(this, arguments);
            };
            window.readImageMetrics = () => ({ tables: drawn.size, edges: relationships });
        });
        const imageStarted = performance.now();
        const [image] = await Promise.all([page.waitForEvent('download', { timeout: 30000 }), page.evaluate(() => {
            const button = document.createElement('button');
            document.querySelector('.relational-board').append(button);
            const capture = window.exportBoardImage(button, 'png');
            button.remove();
            return capture;
        })]);
        assert.match(image.suggestedFilename(), /\.png$/);
        assert.equal(await image.failure(), null);
        imageMetrics = await page.evaluate(() => window.readImageMetrics());
        assert.deepEqual(imageMetrics, { tables: expected, edges: metrics.edges });
        imageMetrics.elapsedMs = Math.round(performance.now() - imageStarted);
        assert.equal(await page.locator('.flow-container').count(), 1);
        assert.equal(await page.evaluate(isHidden, offscreen.id), true);
        assert.deepEqual(errors, []);
    }
    // A fully revealed graph must remain editable and export every table.
    if (process.env.CHECK_EDITING === '1') {
        await page.evaluate(async () => {
            const root = document.querySelector('main[wire\\:id]');
            const wire = window.Livewire.find(root.getAttribute('wire:id'));
            const first = wire.tables[0];
            const name = first.name;
            await wire.renameTable(first.id, name + '_benchmark');
            await wire.renameTable(first.id, name);
            await wire.openSqlPreview();
            window.exportedTables = (wire.sqlPreview.match(/CREATE TABLE/g) || []).length;
        });
        assert.equal(await page.evaluate(() => window.exportedTables), expected);
        await page.reload({ waitUntil: 'domcontentloaded' });
        await page.waitForFunction(count => count >= 250 ? !!document.querySelector('[data-flow-node-id]') && !document.querySelector('[data-erd-rendering=\"true\"]') : document.querySelectorAll('[data-flow-node-id]').length === count,
            expected, { timeout: 120000 });
        assert.deepEqual(errors, []);
    }
    console.log(JSON.stringify({ url: process.argv[2], readyMs, nodes: metrics.nodes, edges: metrics.edges,
        snapshotBytes: metrics.snapshots, maxLongTaskMs: Math.max(0, ...metrics.longTasks),
        totalLongTaskMs: metrics.longTasks.reduce((a, b) => a + b, 0),
        maxFrameGapMs: Math.max(...metrics.frames),
        progressiveCounts: [...new Set(metrics.nodeCounts)].filter(n => n > 0 && n < expected),
        ...(panMetrics ? { panMetrics } : {}),
        ...(imageMetrics ? { imageMetrics } : {}),
    }, null, 2));
} finally {
    await browser.close();
}
