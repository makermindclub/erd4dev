// node tests/browser/drag-benchmark.mjs URL [EXPECTED_TABLES]
// Use disposable performance fixtures: this check moves and saves the first table.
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
        window.dragMetrics = { tasks: [], frames: [] };
        new PerformanceObserver(list => window.dragMetrics.tasks.push(...list.getEntries()
            .map(e => ({ start: e.startTime, ms: e.duration })))).observe({ type: 'longtask', buffered: true });
        let previous = performance.now();
        function frame(time) {
            window.dragMetrics.frames.push({ time, ms: time - previous });
            previous = time;
            requestAnimationFrame(frame);
        }
        requestAnimationFrame(frame);
    });
    const response = await page.goto(process.argv[2], { waitUntil: 'domcontentloaded' });
    assert.equal(response.status(), 200);
    const expected = Number(process.argv[3] || 100);
    await page.waitForFunction(n => document.querySelectorAll('[data-flow-node-id]').length === n
        && !document.querySelector('[data-erd-rendering="true"]'), expected, { timeout: 120000 });
    const before = await page.evaluate(() => {
        const flow = window.Alpine.$data(document.querySelector('.flow-container'));
        const node = flow.nodes[0];
        // Repeated runs can leave fixture tables overlapping. Bring this table
        // above its neighbours so the mouse really grabs the requested node.
        node.zIndex = Math.max(...flow.nodes.map(n => n.zIndex || 0)) + 1;
        // Keep the pointer away from canvas edges: automatic camera panning is
        // a different gesture and would contaminate node-drag measurements.
        flow.setViewport({ x: 200 - node.position.x, y: 160 - node.position.y, zoom: 1 });
        window.draggedNodeId = node.id;
        return { id: node.id, position: { ...node.position }, edges: flow.edges.length,
            incidentEdges: flow.edges.filter(e => e.source === node.id || e.target === node.id).map(e => e.id) };
    });
    await page.waitForTimeout(500);
    const box = await page.locator(`[data-flow-node-id="${before.id}"]`).boundingBox();
    assert.ok(box);
    assert.equal(await page.evaluate(({ x, y }) => document.elementFromPoint(x, y)
        ?.closest('[data-flow-node-id]')?.dataset.flowNodeId, { x: box.x + 6, y: box.y + 6 }), before.id);
    await page.mouse.move(box.x + 6, box.y + 6);
    const start = await page.evaluate(() => performance.now());
    await page.mouse.down();
    for (let step = 1; step <= 20; step++) {
        await page.mouse.move(box.x + 6 + step * 4, box.y + 6 + step * 2);
        await page.waitForTimeout(16);
    }
    const release = await page.evaluate(() => performance.now());
    const update = page.waitForResponse(r => r.url().includes('/erd/update') && r.request().method() === 'POST');
    await page.mouse.up();
    const updateResponse = await update;
    const responseText = await updateResponse.text();
    const payload = JSON.parse(responseText);
    const dispatches = payload.components.flatMap(component => component.effects.dispatches || []);
    if (process.env.EXPECT_INCREMENTAL === '1') {
        assert.equal(payload.components[0].effects.html, undefined, 'a drop must not render the whole board');
        const nodes = dispatches.filter(d => d.name === 'flow:updateNode');
        assert.equal(nodes.length, 1, 'a drop must only acknowledge the moved table');
        assert.equal(nodes[0].params.id, before.id);
        assert.deepEqual(Object.keys(nodes[0].params.changes), ['position']);
        for (const event of dispatches.filter(d => d.name !== 'flow:updateNode')) {
            assert.equal(event.name, 'erd-sync-drag-edges');
            assert.ok(event.params.edges.every(e => before.incidentEdges.includes(e.id)), 'unrelated edges must not change');
        }
    }
    await page.waitForTimeout(1500);
    const result = await page.evaluate(({ start, release }) => {
        const flow = window.Alpine.$data(document.querySelector('.flow-container'));
        function summarize(from, to) {
            const frames = window.dragMetrics.frames.filter(f => f.time > from && f.time <= to).map(f => f.ms).sort((a, b) => a - b);
            return { maxFrameGapMs: frames.at(-1) || 0,
                p95FrameGapMs: frames[Math.ceil(frames.length * 0.95) - 1] || 0,
                maxLongTaskMs: Math.max(0, ...window.dragMetrics.tasks.filter(t => t.start >= from && t.start < to).map(t => t.ms)) };
        }
        return { drag: summarize(start, release), afterRelease: summarize(release, performance.now()),
            position: { ...flow.getNode(window.draggedNodeId).position }, nodes: flow.nodes.length, edges: flow.edges.length,
            invalidPaths: [...document.querySelectorAll('path[d]')].filter(p => /NaN|undefined/.test(p.getAttribute('d'))).length };
    }, { start, release });
    assert.notDeepEqual(result.position, before.position, 'mouse drag must move the table');
    assert.equal(result.nodes, expected);
    assert.equal(result.edges, before.edges);
    assert.equal(result.invalidPaths, 0);
    assert.deepEqual(errors, []);
    const position = { ...result.position };
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.waitForFunction(n => document.querySelectorAll('[data-flow-node-id]').length === n
        && !document.querySelector('[data-erd-rendering="true"]'), expected, { timeout: 120000 });
    const saved = await page.evaluate(id => ({ ...window.Alpine.$data(document.querySelector('.flow-container')).getNode(id).position }), before.id);
    assert.equal(saved.x, Math.round(position.x));
    assert.equal(saved.y, Math.round(position.y));
    console.log(JSON.stringify({ tables: expected, ...result, saved,
        responseBytes: Buffer.byteLength(responseText), htmlBytes: Buffer.byteLength(payload.components[0].effects.html || ''),
        dispatches: dispatches.reduce((counts, d) => { counts[d.name] = (counts[d.name] || 0) + 1; return counts; }, {}),
    }, null, 2));
} finally {
    await browser.close();
}
