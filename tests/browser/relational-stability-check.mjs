import assert from 'node:assert/strict';
import { chromium } from 'playwright';
const browser = await chromium.launch({ args: ['--no-sandbox'] });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const errors = []; page.on('pageerror', e => errors.push(e.message));
    await page.goto(process.argv[2] ?? 'http://127.0.0.1:18080/erd/boards/relational/7');
    await page.waitForFunction(() => document.querySelectorAll('[data-table-view]').length === 5);
    await page.getByLabel('Semantic Zoom', { exact: true }).uncheck();
    await page.getByRole('combobox', { name: 'Table View', exact: true }).selectOption('keys');
    await page.getByLabel('Group Parallel Relationships', { exact: true }).check();
    await page.getByLabel('Column names on edges', { exact: true }).check();
    await page.getByRole('button', { name: 'Arrange', exact: true }).first().click();
    await page.waitForTimeout(1500);
    // Observe every path write, including intermediate values, not only settled frames.
    await page.evaluate(() => {
        const c = document.querySelector('.flow-container'), f = window.Alpine.$data(c);
        window.pathWrites = []; window.labelWrites = [];
        const original = SVGElement.prototype.setAttribute;
        SVGElement.prototype.setAttribute = function (name, value) {
            if (name === 'd' && this.closest('[data-flow-edge-id]') && this.getAttribute('d') !== value) {
                window.pathWrites.push({ id: this.closest('[data-flow-edge-id]').dataset.flowEdgeId, value });
            }
            return original.call(this, name, value);
        };
        window.stableLabels = [...c.querySelectorAll('.erd-relational-label')].map(l => [l.dataset.flowEdgeId,l.style.left,l.style.top]);
        window.stablePaths = Object.fromEntries(f.edges.map(e => [e.id, f.getEdgePathElement(e.id).getAttribute('d')]));
    });
    for (const zoom of [.7, 1.15, .5, 1, .8]) {
        await page.evaluate(zoom => {
            const f = window.Alpine.$data(document.querySelector('.flow-container'));
            f.setViewport({ x: 150 - zoom * 300, y: 60, zoom });
            f._refreshEdgePaths(new Set(f.nodes.map(n => n.id)));
        }, zoom);
        await page.waitForTimeout(160);
    }
    const stable = await page.evaluate(() => {
        const c = document.querySelector('.flow-container'), f = window.Alpine.$data(c);
        const labels = [...c.querySelectorAll('.erd-relational-label')].filter(l => l.style.visibility !== 'hidden').map(l => l.textContent.trim());
        return { changedWrites: window.pathWrites.length, labels,
            labelsStable: JSON.stringify(window.stableLabels) === JSON.stringify([...c.querySelectorAll('.erd-relational-label')].map(l => [l.dataset.flowEdgeId,l.style.left,l.style.top])),
            visibleEdges: f.edges.filter(e => f.getEdgePathElement(e.id).closest('svg').style.visibility !== 'hidden').length };
    });
    assert.equal(stable.changedWrites, 0, 'camera changes and native fast redraw must never replace a canonical path');
    assert.ok(stable.labels.some(t => t.includes('×2')));
    assert.equal(stable.labelsStable,true,'camera changes must not reposition labels on the path midpoint');
    assert.ok(stable.labels.every(t => !/r\d+ ·|relationships|updated_by ·.*updated_by/.test(t)));
    await page.evaluate(() => {
        document.documentElement.classList.add('dark');
        const c=document.querySelector('.flow-container'),f=window.Alpine.$data(c),rect=c.getBoundingClientRect();
        const minX=Math.min(...f.nodes.map(n=>n.position.x)),minY=Math.min(...f.nodes.map(n=>n.position.y));
        const maxX=Math.max(...f.nodes.map(n=>n.position.x+n.dimensions.width)),maxY=Math.max(...f.nodes.map(n=>n.position.y+n.dimensions.height));
        const zoom=Math.min(1,(rect.width-300)/(maxX-minX),(rect.height-110)/(maxY-minY));
        f.setViewport({x:(rect.width-(maxX-minX)*zoom)/2-minX*zoom,y:50-minY*zoom,zoom});
    });
    await page.waitForTimeout(200);
    const overlaps = await page.evaluate(() => {
        const nodes=[...document.querySelectorAll('[data-flow-node-id]')].map(n=>n.getBoundingClientRect());
        const labels=[...document.querySelectorAll('.erd-relational-label')].map(l=>l.getBoundingClientRect());
        return labels.reduce((count,a)=>count+nodes.filter(b=>a.left<b.right&&a.right>b.left&&a.top<b.bottom&&a.bottom>b.top).length,0);
    });
    assert.equal(overlaps,0,'captions must not cover tables or self-loop endpoints');
    stable.labelNodeOverlaps=overlaps;
    await page.screenshot({ path: '/tmp/erd-relationships-stable.png' });
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ ...stable, errors }));
} finally { await browser.close(); }
