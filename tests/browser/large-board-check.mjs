// Exercise virtualization, editing and overview on a disposable 100-table fixture.
import assert from 'node:assert/strict';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const browser = await chromium.launch({ ...(process.env.CHROME_BIN ? { executablePath: process.env.CHROME_BIN } : {}), args: ['--no-sandbox'] });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    page.setDefaultTimeout(30000);
    const errors = []; page.on('pageerror', error => errors.push(error.message));
    await page.goto(process.argv[2], { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => document.querySelectorAll('[data-flow-node-id]').length === 100
        && !document.querySelector('[data-erd-rendering="true"]'));
    await page.getByRole('combobox', { name: 'Table View', exact: true }).selectOption('full');
    await page.waitForFunction(() => document.querySelectorAll('[data-erd-details="true"]').length > 0);
    const mounted = await page.locator('[data-erd-details="true"]').count();
    assert.ok(mounted < 100, 'offscreen tables must not mount their controls');
    assert.equal(await page.locator('.flow-minimap-nodes rect').count(), 100);
    assert.equal(await page.locator('#structure-title').count(), 0);
    const target = await page.evaluate(() => {
        const flow = window.Alpine.$data(document.querySelector('.flow-container'));
        const node = flow.nodes.at(-1);
        flow.setCenter(node.position.x + node.dimensions.width / 2, node.position.y + node.dimensions.height / 2);
        return node.id;
    });
    const table = page.locator(`[data-flow-node-id="${target}"]`);
    await table.locator('[data-erd-details="true"]').waitFor();
    await page.waitForFunction(() => document.querySelectorAll('[data-flow-node-id]')[0]
        .querySelector('[data-erd-details="false"]'));
    const column = table.getByRole('textbox', { name: 'Column name', exact: true }).nth(2);
    const original = await column.inputValue();
    await column.fill(original + '_check'); await column.press('Tab');
    await page.waitForFunction(({ target, name }) => window.Alpine.$data(document.querySelector('.flow-container'))
        .getNode(target).data.columns[2].name === name, { target, name: original + '_check' });
    await column.fill(original); await column.press('Tab');
    await page.waitForFunction(({ target, name }) => window.Alpine.$data(document.querySelector('.flow-container'))
        .getNode(target).data.columns[2].name === name, { target, name: original });
    await page.evaluate(() => {
        document.activeElement?.blur();
        const flow = window.Alpine.$data(document.querySelector('.flow-container'));
        flow.setViewport({ ...flow.viewport, zoom: 0.2 });
    });
    await page.waitForFunction(() => document.querySelectorAll('[data-erd-details="true"]').length === 0);
    await page.evaluate(target => {
        const flow = window.Alpine.$data(document.querySelector('.flow-container'));
        const node = flow.getNode(target);
        flow.setViewport({ x: 400 - node.position.x, y: 150 - node.position.y, zoom: 1 });
    }, target);
    await table.locator('[data-erd-details="true"]').waitFor();
    assert.equal(await column.inputValue(), original);
    assert.equal(await page.locator('.flow-minimap-nodes rect').count(), 100);
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ mountedDetailedTables: mounted, modelTables: 100, minimapTables: 100,
        panToOffscreenTable: true, editAndRestore: true, zoomOutAndIn: true, errors }));
} finally { await browser.close(); }
