// Disposable network fixtures only: sample database with parents/children and
// one FK; Oracle uses an APP_USER in FREEPDB1 with the same fixture tables.
// Optional ERD_QA_*_HOST, ERD_QA_PASSWORD_FILE, ERD_QA_CA, ERD_QA_WRONG_HOST,
// ERD_QA_SQLITE_FILE and CHROME_BIN enable real connection checks.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const password = process.env.ERD_QA_PASSWORD_FILE
    ? (await readFile(process.env.ERD_QA_PASSWORD_FILE, 'utf8')).trim()
    : process.env.ERD_QA_PASSWORD;
const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN || undefined, args: ['--no-sandbox'] });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    page.setDefaultTimeout(90000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const base = process.argv[2] || 'http://127.0.0.1:18086';
    const open = () => page.goto(`${base}/erd/import/database`);
    const field = name => page.locator(`[name=${name}]`);
    await open();
    for (const driver of ['pgsql', 'mysql', 'mariadb', 'sqlsrv', 'sqlite', 'aurora-mysql', 'oracle']) {
        await field('driver').selectOption(driver);
        assert.equal(await field('host').isVisible(), driver !== 'sqlite');
        assert.equal(await page.getByRole('button', { name: 'Browse databases', exact: true }).isVisible(), !['sqlite', 'oracle'].includes(driver));
        if (driver === 'sqlsrv') assert.equal(await field('port').getAttribute('placeholder'), '1433');
        if (driver === 'oracle') assert.equal(await field('port').getAttribute('placeholder'), '1521');
        if (driver === 'aurora-mysql') assert.equal(await field('tls').inputValue(), 'aws');
        for (const theme of ['light', 'dark']) {
            await page.evaluate(theme => window.setErdTheme(theme), theme);
            for (const width of [1440, 390, 320]) {
                await page.setViewportSize({ width, height: 1000 });
                assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            }
        }
    }
    const test = async () => {
        await page.getByRole('button', { name: 'Test connection', exact: true }).click();
        await page.waitForFunction(() => document.querySelector('#erd-connection-status').dataset.state !== 'pending');
        return page.locator('#erd-connection-status').innerText();
    };
    const network = async (driver, host, username, database, tls) => {
        assert(password, 'Provide disposable fixture credentials.');
        await open();
        await field('driver').selectOption(driver);
        await field('host').fill(host);
        await field('username').fill(username);
        await field('password').fill(password);
        await field('database').fill(database);
        await field('name').fill(`Fixture ${driver}`);
        await field('tls').selectOption(tls);
        if (tls === 'custom') await field('ca').setInputFiles(process.env.ERD_QA_CA);
    };
    const imported = async driver => {
        const importStarted = Date.now();
        const waiting = page.waitForResponse(r => r.url().endsWith('/erd/import/database') && r.request().method() === 'POST');
        await page.getByRole('button', { name: 'Import schema', exact: false }).click();
        const response = await waiting;
        assert.equal(response.status(), 200);
        // Use the resulting page rather than reading a response body that a fast
        // navigation may evict. This also leaves multipart uploads untouched.
        await page.waitForURL('**/erd/boards/relational/*');
        console.log(JSON.stringify({ driver, importMs: Date.now() - importStarted }));
        const counts = await page.evaluate(() => {
            const wire = Livewire.find(document.querySelector('main[wire\\:id]').getAttribute('wire:id'));
            return { tables: wire.tables.length, links: wire.foreignKeys.length, dialect: wire.dialect };
        });
        assert.deepEqual(counts, { tables: 2, links: 1, dialect: driver });
        assert(!(await page.content()).includes('private-row-canary'));
        if (password) assert(!(await page.content()).includes(password));
    };
    if (process.env.ERD_QA_MYSQL_HOST && process.env.ERD_QA_CA) {
        await network('aurora-mysql', process.env.ERD_QA_MYSQL_HOST, 'root', 'sample', 'custom');
        assert.equal(await test(), 'Connection successful.');
        if (process.env.ERD_QA_WRONG_HOST) {
            await field('host').fill(process.env.ERD_QA_WRONG_HOST);
            assert((await test()).includes('operation failed'));
        }
    }
    if (process.env.ERD_QA_SQLSERVER_HOST) {
        await network('sqlsrv', process.env.ERD_QA_SQLSERVER_HOST, 'sa', 'sample', 'verify');
        assert((await test()).includes('operation failed'), 'Self-signed fixture must fail system trust.');
        await field('tls').selectOption('require');
        assert.equal(await test(), 'Connection successful.');
        await imported('sqlsrv');
    }
    if (process.env.ERD_QA_ORACLE_HOST) {
        await network('oracle', process.env.ERD_QA_ORACLE_HOST, process.env.ERD_QA_ORACLE_USER || 'erd_reader', process.env.ERD_QA_ORACLE_SERVICE || 'FREEPDB1', 'disabled');
        assert.equal(await test(), 'Connection successful.');
        await imported('oracle');
    }
    if (process.env.ERD_QA_SQLITE_FILE) {
        await open();
        await field('driver').selectOption('sqlite');
        await field('sqlite_file').setInputFiles(process.env.ERD_QA_SQLITE_FILE);
        await field('name').fill('Fixture sqlite');
        assert.equal(await test(), 'Connection successful.');
        await imported('sqlite');
    }
    assert.deepEqual(errors, []);
    console.log('PASS: driver-specific forms, responsive themes and enabled disposable database fixtures.');
} finally {
    await browser.close();
}
