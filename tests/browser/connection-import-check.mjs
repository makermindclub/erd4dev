// Run against a disposable standalone host. Optional real database fixtures:
// ERD_QA_PASSWORD, ERD_QA_PG_HOST, ERD_QA_MYSQL_HOST, ERD_QA_CA (PEM path).
import { chromium } from 'playwright';
import assert from 'node:assert/strict';
const browser = await chromium.launch({
    executablePath: process.env.CHROME_BIN || undefined,
    args: ['--no-sandbox'],
});
try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const base = process.argv[2] ?? 'http://127.0.0.1:18081';
    await page.goto(`${base}/erd`);
    await page.locator('.erd-dashboard-import-options').getByRole('button', { name: 'Database', exact: true }).click();
    await page.waitForURL('**/erd/import/database');
    for (const theme of ['light', 'dark']) {
        await page.evaluate(theme => window.setErdTheme(theme), theme);
        for (const width of [1440, 768, 390, 320]) {
            await page.setViewportSize({ width, height: 1000 });
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `Overflow: ${theme}, ${width}`);
            const field = page.locator('[name=host]');
            assert.equal(await field.evaluate(el => getComputedStyle(el).minHeight), '44px');
            if (width === 1440 || width === 390) await page.screenshot({ path: `/tmp/erd-connection-${theme}-${width}.png`, fullPage: true });
        }
    }
    await page.locator('[name=tls]').selectOption('mutual');
    for (const name of ['ca', 'cert', 'key']) assert(await page.locator(`[name=${name}]`).isVisible());
    await page.locator('[name=driver]').selectOption('mysql');
    assert.equal(await page.locator('[name=tls]').inputValue(), 'mutual');
    await page.locator('[name=tls]').selectOption('disabled');
    assert(await page.locator('#erd-tls-warning').isVisible());
    assert.equal(await page.locator('[name=ca]').isVisible(), false);
    await page.locator('[name=password]').fill('browser-private-canary');
    await page.getByRole('button', { name: 'Clear form' }).click();
    assert.equal(await page.locator('[name=password]').inputValue(), '');
    assert.equal(await page.locator('[name=tls]').inputValue(), 'verify');
    assert(await page.evaluate(() => !JSON.stringify({ ...localStorage, ...sessionStorage }).includes('browser-private-canary')));
    for (const [driver, host, username] of [
        ['pgsql', process.env.ERD_QA_PG_HOST, 'postgres'],
        ['mysql', process.env.ERD_QA_MYSQL_HOST, 'root'],
    ]) {
        if (!host) continue;
        await page.goto(`${base}/erd/import/database`);
        await page.locator('[name=driver]').selectOption(driver);
        await page.locator('[name=host]').fill(host);
        await page.locator('[name=username]').fill(username);
        await page.locator('[name=password]').fill(process.env.ERD_QA_PASSWORD);
        if (process.env.ERD_QA_CA) {
            // A self-signed fixture must fail with system trust; verified TLS must not downgrade.
            await page.locator('[name=tls]').selectOption('verify');
            await page.getByRole('button', { name: 'Test connection', exact: true }).click();
            await page.waitForFunction(() => document.querySelector('#erd-connection-status').dataset.state === 'error');
            assert(!(await page.locator('#erd-connection-status').innerText()).includes(process.env.ERD_QA_PASSWORD));
        }
        await page.locator('[name=tls]').selectOption(process.env.ERD_QA_CA ? 'custom' : 'disabled');
        if (process.env.ERD_QA_CA) await page.locator('[name=ca]').setInputFiles(process.env.ERD_QA_CA);
        await page.getByRole('button', { name: 'Test connection', exact: true }).click();
        await page.waitForFunction(() => document.querySelector('#erd-connection-status').dataset.state !== 'pending');
        assert.equal(await page.locator('#erd-connection-status').innerText(), 'Connection successful.');
        await page.getByRole('button', { name: 'Browse databases', exact: true }).click();
        await page.locator('#erd-database-picker').waitFor();
        await page.locator('#erd-database-picker select').selectOption('sample');
        await page.getByRole('button', { name: 'Use database', exact: true }).click();
        await page.waitForFunction(() => document.querySelector('[name=database]').value === 'sample');
        await page.locator('[name=name]').fill(`QA ${driver}`);
        await page.getByRole('button', { name: 'Import schema', exact: false }).click();
        await page.waitForURL('**/erd/boards/relational/*');
        assert((await page.content()).includes('customers'));
        assert(!(await page.content()).includes(process.env.ERD_QA_PASSWORD));
        // Only schema metadata belongs in the imported model.
        assert(!(await page.content()).includes('private-row-canary'));
    }
    if (process.env.ERD_QA_COMPOSER_URL) {
        await page.goto(`${process.env.ERD_QA_COMPOSER_URL}/erd`);
        await page.locator('.erd-dashboard-import-options').getByRole('button', { name: 'Database', exact: true }).click();
        await page.getByRole('heading', { name: 'Import database connection', exact: true }).waitFor();
        assert.equal(await page.locator('.er-configured-connection').count(), 1);
        assert.equal(await page.locator('.er-configured-connections select, .er-configured-connections input').count(), 0);
        assert.equal(await page.locator('input[type=password]').count(), 0);
        for (const theme of ['light', 'dark']) {
            await page.evaluate(theme => window.setErdTheme(theme), theme);
            for (const width of [1440, 390, 320]) {
                await page.setViewportSize({ width, height: 1000 });
                assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
                if (width !== 320) await page.screenshot({ path: `/tmp/erd-package-connection-${theme}-${width}.png` });
            }
        }
    }
    assert.deepEqual(errors, []);
    console.log('PASS: standalone navigation, responsive themes, TLS fields, secret clearing and configured database import journeys.');
} finally {
    await browser.close();
}
