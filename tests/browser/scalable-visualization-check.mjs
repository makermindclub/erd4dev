import assert from 'node:assert/strict';
import { chromium } from 'playwright';
const browser = await chromium.launch({ args: ['--no-sandbox'] });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, acceptDownloads: true });
    page.setDefaultTimeout(30000);
    const errors = []; page.on('pageerror', e => errors.push(e.message));
    await page.goto(process.argv[2] ?? 'http://127.0.0.1:18080/erd/boards/relational/1');
    await page.waitForFunction(() => document.querySelectorAll('[data-table-view]').length > 0 && !document.querySelector('[data-erd-rendering="true"]'));
    await page.getByRole('button', { name: 'Collapse All Tables', exact: true }).click();
    await page.waitForFunction(() => !document.querySelector('[data-table-view="full"]'));
    const initial = await page.evaluate(() => {
        const flow = window.Alpine.$data(document.querySelector('.flow-container'));
        return { count: flow.nodes.length, inputs: document.querySelectorAll('.rel-node input').length,
            area: flow.nodes.reduce((s, n) => s + n.dimensions.width * n.dimensions.height, 0),
            positions: JSON.stringify(flow.nodes.map(n => n.position)), data: JSON.stringify(flow.nodes.map(n => n.data.columns)) };
    });
    assert.equal(initial.inputs, 0);
    const first = page.locator('[data-table-view]').first();
    await first.getByRole('button', { name: 'Expand table', exact: true }).click({ force: true });
    await page.waitForFunction(() => document.querySelectorAll('[data-table-view="full"]').length === 1);
    await first.getByRole('textbox', { name: 'Column name', exact: true }).first().waitFor();
    assert.equal(await page.locator('[data-table-view="compact"]').count(), initial.count - 1);
    await first.getByRole('button', { name: 'Collapse table', exact: true }).click({ force: true });
    await page.waitForFunction(() => document.querySelectorAll('.rel-node input').length === 0);
    await page.getByRole('combobox', { name: 'Table View', exact: true }).selectOption('keys');
    await page.waitForFunction(() => !document.querySelector('[data-table-view="compact"]'));
    assert.equal(await page.locator('.rel-node input').count(), 0);
    const keysArea = await page.evaluate(() => window.Alpine.$data(document.querySelector('.flow-container')).nodes.reduce((s,n)=>s+n.dimensions.width*n.dimensions.height,0));
    assert.ok(keysArea > initial.area);
    await page.getByRole('combobox', { name: 'Table View', exact: true }).selectOption('full');
    await page.waitForFunction(() => document.querySelector('[data-table-view="full"] .rel-node input'));
    const full = await page.evaluate(() => {
        const flow = window.Alpine.$data(document.querySelector('.flow-container'));
        return { area: flow.nodes.reduce((s,n)=>s+n.dimensions.width*n.dimensions.height,0),positions:JSON.stringify(flow.nodes.map(n=>n.position)),data:JSON.stringify(flow.nodes.map(n=>n.data.columns)) };
    });
    assert.ok(full.area > keysArea); assert.equal(full.positions, initial.positions); assert.equal(full.data, initial.data);
    await page.getByRole('button', { name: 'Collapse All Tables', exact: true }).click();
    await page.waitForFunction(() => !document.querySelector('[data-table-view="full"]'));
    await page.getByRole('button', { name: 'Arrange', exact: true }).first().click();
    await page.waitForTimeout(2000);
    const geometry = await page.evaluate(() => {
        const canvas = document.querySelector('.flow-container'), flow=window.Alpine.$data(canvas);
        const nodes=flow.nodes;let overlaps=0;
        for(let i=0;i<nodes.length;i++)for(let j=i+1;j<nodes.length;j++){
            const a=nodes[i],b=nodes[j]; if(a.position.x+a.dimensions.width>b.position.x&&b.position.x+b.dimensions.width>a.position.x&&a.position.y+a.dimensions.height>b.position.y&&b.position.y+b.dimensions.height>a.position.y)overlaps++;
        }
        const paths=[...canvas.querySelectorAll('.flow-edge-svg path:nth-child(2)')];
        return { overlaps, paths: paths.length, markers: paths.filter(p=>!p.hasAttribute('marker-start')&&p.hasAttribute('marker-end')).length,
            invalid:paths.filter(p=>/NaN|undefined|Infinity/.test(p.getAttribute('d'))).length,positions:JSON.stringify(nodes.map(n=>n.position)) };
    });
    assert.equal(geometry.overlaps,0); assert.equal(geometry.invalid,0); assert.equal(geometry.markers,geometry.paths);
    const path = page.locator('path[data-erd-description][tabindex="0"]').first();
    await path.focus(); await page.locator('.rel-relationship-tooltip').waitFor();
    assert.ok((await page.locator('.rel-relationship-tooltip').innerText()).includes('→'));
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Arrange', exact: true }).first().click(); await page.waitForTimeout(1500);
    assert.equal(await page.evaluate(()=>JSON.stringify(window.Alpine.$data(document.querySelector('.flow-container')).nodes.map(n=>n.position))),geometry.positions);
    await page.screenshot({ path: '/tmp/erd-scalable-compact.png' });
    await page.reload(); await page.waitForFunction(() => document.querySelectorAll('[data-table-view]').length > 0);
    assert.equal(await page.getByRole('combobox', { name:'Table View',exact:true }).inputValue(),'compact');
    assert.deepEqual(errors,[]);
    console.log(JSON.stringify({tables:initial.count,compactArea:initial.area,keysArea,fullArea:full.area,geometry,errors}));
} finally { await browser.close(); }
