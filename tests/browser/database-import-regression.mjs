// Disposable MySQL fixture: bee_entregame and beetesting each contain 191 tables.
// The selected schema has 2876 columns, 79 FKs and the three incompatible targets
// reproduced in PackageIntegrationTest. Supply only test credentials.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const password = process.env.ERD_QA_PASSWORD_FILE
    ? (await readFile(process.env.ERD_QA_PASSWORD_FILE, 'utf8')).trim()
    : process.env.ERD_QA_PASSWORD;
assert(password, 'Supply a disposable MySQL fixture password.');
const browser = await chromium.launch({
    executablePath: process.env.CHROME_BIN || undefined,
    args: ['--no-sandbox'],
});
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    page.setDefaultTimeout(120000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const base = process.argv[2] || 'http://127.0.0.1:18084';
    await page.goto(`${base}/erd/import/database`);
    await page.locator('[name=driver]').selectOption('mysql');
    await page.locator('[name=host]').fill(process.env.ERD_QA_MYSQL_HOST || 'erd-scope-mysql');
    await page.locator('[name=username]').fill(process.env.ERD_QA_USERNAME || 'root');
    await page.locator('[name=password]').fill(password);
    await page.locator('[name=tls]').selectOption('disabled');
    await page.locator('[name=database]').fill('bee_entregame');
    await page.locator('[name=name]').fill('MySQL import regression');
    await page.getByRole('button', { name: 'Test connection', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('#erd-connection-status').dataset.state !== 'pending');
    assert.equal(await page.locator('#erd-connection-status').innerText(), 'Connection successful.');
    const importing = page.waitForResponse(response => response.url().endsWith('/erd/import/database') && response.request().method() === 'POST');
    await page.getByRole('button', { name: 'Import schema', exact: false }).click();
    const response = await importing;
    assert.equal(response.status(), 200, 'Expected a successful import response.');
    const result = await response.json();
    assert(result.redirect, 'Expected a diagram URL.');
    await page.waitForURL(result.redirect);
    await page.waitForFunction(() => window.Livewire && document.querySelector('main[wire\\:id]'));
    const counts = await page.evaluate(() => {
        const wire = window.Livewire.find(document.querySelector('main[wire\\:id]').getAttribute('wire:id'));
        return { tables: wire.tables.length, columns: wire.tables.reduce((sum, table) => sum + table.columns.length, 0),
            links: wire.foreignKeys.length, omitted: wire.warnings.filter(note => note.startsWith('Omitted foreign key ')).length };
    });
    assert.deepEqual(counts, { tables: 191, columns: 2876, links: 76, omitted: 3 });
    assert(!(await page.content()).includes(password));
    assert(!(await page.content()).includes('private-row-canary'));
    await page.waitForFunction(() => document.querySelectorAll('[data-flow-node-id]').length === 191 && !document.querySelector('[data-erd-rendering=true]'));
    const notes = page.locator('.rel-import-notes');
    await notes.locator('summary').click();
    for (const source of ['entregadors_conquistas(conquista_id)', 'entregadors_stickers(sticker_id)', 'ifood_merchant(empresa_id)']) {
        assert((await notes.innerText()).includes(source));
    }
    for (const theme of ['dark', 'light']) {
        await page.evaluate(theme => window.setErdTheme(theme), theme);
        for (const width of [1440, 390, 320]) {
            await page.setViewportSize({ width, height: 1000 });
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            assert((await notes.locator('ul').boundingBox()).height <= 160);
            assert((await page.locator('.flow-container').boundingBox()).height > 200);
            if (width !== 320) await page.screenshot({ path: `/tmp/erd-import-notes-${theme}-${width}.png` });
        }
    }
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ url: result.redirect, ...counts, browserErrors: errors.length }));
} finally {
    await browser.close();
}
