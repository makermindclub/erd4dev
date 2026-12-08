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
        window.renderMetrics = { longTasks: [], frames: [], nodeCounts: [] };
        new PerformanceObserver(list => {
            window.renderMetrics.longTasks.push(...list.getEntries().map(e => e.duration));
        }).observe({ type: 'longtask', buffered: true });
        let previous = performance.now();
        function frame(now) {
            window.renderMetrics.frames.push(now - previous);
            window.renderMetrics.nodeCounts.push(document.querySelectorAll('[data-flow-node-id]').length);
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
    await page.waitForFunction(count => document.querySelectorAll('[data-flow-node-id]').length === count,
        expected, { timeout: 120000 });
    await page.waitForFunction(() => !document.querySelector('[data-erd-rendering="true"]'), null, { timeout: 120000 });
    const readyMs = Date.now() - started;
    await page.waitForTimeout(500);
    const metrics = await page.evaluate(() => {
        cancelAnimationFrame(window.renderFrame);
        const flow = window.Alpine.$data(document.querySelector('.flow-container'));
        return { ...window.renderMetrics, nodes: flow.nodes.length, edges: flow.edges.length,
            domNodes: document.querySelectorAll('[data-flow-node-id]').length,
            snapshots: [...document.querySelectorAll('[wire\\:snapshot]')].map(el =>
                new TextEncoder().encode(el.getAttribute('wire:snapshot')).length),
            brokenPaths: [...document.querySelectorAll('path[d]')].filter(el => /NaN|undefined/.test(el.getAttribute('d'))).length };
    });
    assert.equal(metrics.nodes, expected);
    assert.equal(metrics.domNodes, expected);
    assert.equal(metrics.brokenPaths, 0);
    assert.deepEqual(errors, []);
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
        await page.waitForFunction(count => document.querySelectorAll('[data-flow-node-id]').length === count,
            expected, { timeout: 120000 });
        assert.deepEqual(errors, []);
    }
    console.log(JSON.stringify({ url: process.argv[2], readyMs, nodes: metrics.nodes, edges: metrics.edges,
        snapshotBytes: metrics.snapshots, maxLongTaskMs: Math.max(0, ...metrics.longTasks),
        totalLongTaskMs: metrics.longTasks.reduce((a, b) => a + b, 0),
        maxFrameGapMs: Math.max(...metrics.frames),
        progressiveCounts: [...new Set(metrics.nodeCounts)].filter(n => n > 0 && n < expected),
    }, null, 2));
} finally {
    await browser.close();
}
