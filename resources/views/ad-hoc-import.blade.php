@component('erd::layouts.app', ['title' => 'Connect a database · ERD4Dev'])
<main class="erd-dashboard er-connect">
    <div class="er-connect-shell">
        <nav class="er-connect-nav" aria-label="Navigation">
            <a href="{{ route('erd.dashboard') }}">← Back to projects</a>
            <button type="button" id="erd-connect-theme">Switch theme</button>
        </nav>
        <header class="er-connect-header">
            <p class="erd-dashboard-kicker">DATABASE IMPORT</p>
            <h1>Your database.<br><span>A clearer view.</span></h1>
            <p>Connect once to turn your existing schema into an editable model. Only tables, columns and keys are read. Your source database stays untouched.</p>
        </header>
        <div class="er-connect-layout">
            <form id="erd-connection" class="er-connect-card" action="{{ route('erd.import.database.store') }}" method="post" enctype="multipart/form-data" autocomplete="off" novalidate>
                @csrf
                <fieldset class="er-connect-section">
                    <legend><span>01</span> Connection details</legend>
                    <p>Use a database account with permission to read schema metadata.</p>
                    <div class="er-connect-grid">
                        <label class="er-connect-field">Database engine
                            <select name="driver">
                                <option value="pgsql">PostgreSQL</option>
                                <option value="mysql">MySQL</option>
                                <option value="mariadb">MariaDB</option>
                                <option value="aurora-mysql">AWS Aurora MySQL</option>
                                <option value="sqlsrv">SQL Server / Azure SQL</option>
                                <option value="oracle">Oracle</option>
                                <option value="sqlite">SQLite file</option>
                            </select>
                        </label>
                        <label class="er-connect-field" data-network>Port <input name="port" type="number" min="1" max="65535" placeholder="5432"><small>Leave blank to use the engine default.</small></label>
                        <label class="er-connect-field er-connect-wide" data-network>Host or IP <input name="host" required maxlength="253" placeholder="db.example.com" spellcheck="false" autocapitalize="none"><small>The address must be reachable from this container.</small></label>
                        <label class="er-connect-field" data-network>Username <input name="username" required maxlength="128" spellcheck="false" autocapitalize="none"></label>
                        <label class="er-connect-field" data-network>Password or IAM token <input name="password" type="password" maxlength="16384" autocomplete="off"><small>Kept in this form only until you leave or clear it.</small></label>
                        <label class="er-connect-field er-connect-wide" data-network><span id="erd-database-label">Database</span><input name="database" maxlength="128" placeholder="app_database" spellcheck="false"><small>Enter a name, or browse databases accessible to this account. PostgreSQL browses through “postgres” when this is blank.</small></label>
                        <label class="er-connect-field er-connect-wide" id="erd-auth-mode">Authentication
                            <select name="auth_mode"><option value="password">Database password</option><option value="iam">AWS IAM token (generated externally)</option></select>
                            <small>IAM requires verified TLS. Use a fresh token; AWS account access keys are not database passwords.</small>
                        </label>
                        <label class="er-connect-field er-connect-wide" id="erd-sqlite-upload" hidden>SQLite database file
                            <input name="sqlite_file" type="file" accept=".sqlite,.sqlite3,.db,application/vnd.sqlite3">
                            <small>Maximum 50 MB. The file is uploaded temporarily and opened read-only. Only schema metadata is saved; records are discarded with the temporary copy. Upload a consistent SQLite backup.</small>
                        </label>
                    </div>
                    <div class="er-connect-tools"><button type="submit" value="test">Test connection</button><button type="submit" value="list" id="erd-browse-databases">Browse databases</button></div>
                </fieldset>
                <fieldset class="er-connect-section" id="erd-security-section">
                    <legend><span>02</span> Transport security</legend>
                    <label class="er-connect-field">TLS mode
                        <select name="tls">
                            <option value="verify">Verify server identity · system CA</option>
                            <option value="aws" data-cloud>Verify server identity · AWS RDS CA bundle</option>
                            <option value="custom" data-client-tls>Verify server identity · custom CA</option>
                            <option value="mutual" data-client-tls>Mutual TLS · CA + client certificate</option>
                            <option value="require" data-postgres>Require encryption · no identity verification</option>
                            <option value="disabled">Disabled · unencrypted connection</option>
                        </select>
                        <small>For verified TLS, use the hostname on the server certificate.</small>
                    </label>
                    <p id="erd-oracle-help" hidden>Oracle uses verified TCPS. For private CAs or mutual TLS, configure a read-only Oracle wallet on the server using ERD_ORACLE_WALLET.</p>
                    <p id="erd-tls-warning" class="er-connect-warning" hidden></p>
                    <div class="er-connect-grid">
                        <label class="er-connect-field er-connect-wide" data-tls="custom mutual">CA certificate (PEM) <input name="ca" type="file" accept=".pem,.crt,.cer"><small>Maximum 64 KB per file.</small></label>
                        <label class="er-connect-field" data-tls="mutual">Client certificate (PEM) <input name="cert" type="file" accept=".pem,.crt,.cer"></label>
                        <label class="er-connect-field" data-tls="mutual">Client private key (PEM) <input name="key" type="file" accept=".pem,.key"><small>Upload an unencrypted PEM key.</small></label>
                    </div>
                </fieldset>
                <fieldset class="er-connect-section" id="erd-table-selection">
                    <legend><span id="erd-tables-step">03</span> Tables on your canvas</legend>
                    <p>Open the whole schema, or start with a few tables and reveal their neighbors later. The complete schema snapshot stays on the server; only selected tables are sent to the canvas.</p>
                    <label class="er-connect-toggle"><input type="radio" name="table_scope" value="all" checked><span>All tables</span></label>
                    <label class="er-connect-toggle"><input type="radio" name="table_scope" value="selected"><span>Choose tables or a group</span></label>
                    <div class="er-connect-tools"><button type="submit" value="tables">Load table list</button><span id="erd-table-count" role="status"></span></div>
                    <div id="erd-table-picker" hidden>
                        <label class="er-connect-field">Find tables<input type="search" id="erd-table-search" placeholder="Search by name or prefix"></label>
                        <div class="er-connect-tools"><button type="button" id="erd-table-select-matches">Select matches</button><button type="button" id="erd-table-clear">Clear selection</button></div>
                        <div id="erd-table-options" class="rel-table-options"></div>
                        <label class="er-connect-field">Group name (optional)<input name="table_group_name" maxlength="60" placeholder="E.g. People and organizations"></label>
                    </div>
                </fieldset>
                <fieldset class="er-connect-section">
                    <legend><span id="erd-project-step">04</span> Your imported project</legend>
                    <label class="er-connect-field">Project name <input name="name" maxlength="120" placeholder="E.g. application schema"></label>
                    <label class="er-connect-toggle"><input type="checkbox" name="hide_laravel" value="1" checked><span><strong>Hide Laravel internal tables</strong><small>Keep application tables, including users. Omit cache, jobs and sessions.</small></span></label>
                </fieldset>
                <div id="erd-connection-status" class="er-connect-status" role="status" aria-live="polite" tabindex="-1" hidden></div>
                <footer class="er-connect-actions"><button type="button" id="erd-clear-connection">Clear form</button><button type="submit" value="import" class="er-connect-primary">Import schema →</button></footer>
            </form>
            <aside class="er-connect-aside">
                <div><span class="er-connect-badge">ONE-TIME CONNECTION</span><h2>Your credentials stay temporary.</h2><p>Credentials are used for each request, then discarded by the server. Passwords and private keys are never saved in diagrams.</p><p>Uploaded TLS files are restricted to the server process and deleted after the operation.</p></div>
                <div><h2>Connecting to AWS RDS / Aurora?</h2><p>Use your RDS endpoint and database username. Paste a freshly generated IAM authentication token in the password field, or use your database password.</p><p>Choose the AWS RDS CA bundle TLS mode to verify the server with the bundled AWS certificates, or upload your own CA. AWS account access keys are not database credentials.</p><a href="https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/UsingWithRDS.IAMDBAuth.Connecting.html" target="_blank" rel="noreferrer">AWS connection guide ↗</a></div>
                <div><h2>Before connecting</h2><p>Use HTTPS for remote access. Private networks may need a VPN or tunnel configured on the Docker host.</p><p>This imports schema metadata only. It does not copy records or execute imported SQL.</p></div>
            </aside>
        </div>
    </div>
    <dialog id="erd-database-picker" class="er-connect-picker" aria-labelledby="erd-database-picker-title">
        <form method="dialog"><h2 id="erd-database-picker-title">Choose a database</h2><p>Databases visible to the connected account.</p><label class="er-connect-field">Database <select required></select></label><div class="er-connect-actions"><button value="cancel" formnovalidate>Cancel</button><button value="select" class="er-connect-primary">Use database</button></div></form>
    </dialog>
</main>
<script>
(() => {
    const form = document.querySelector('#erd-connection');
    const status = document.querySelector('#erd-connection-status');
    const picker = document.querySelector('#erd-database-picker');
    const databases = picker.querySelector('select');
    const tls = form.elements.tls;
    const warning = document.querySelector('#erd-tls-warning');
    let pending = false;
    let previousDriver = form.elements.driver.value;
    const updateTls = () => {
        const driver = form.elements.driver.value;
        const sqlite = driver === 'sqlite';
        const server = driver === 'sqlsrv';
        const oracle = driver === 'oracle';
        const cloud = ['mysql', 'mariadb', 'pgsql', 'aurora-mysql'].includes(driver);
        if (driver !== previousDriver && driver === 'aurora-mysql') tls.value = 'aws';
        if (sqlite && driver !== previousDriver) form.elements.password.value = '';
        previousDriver = driver;
        form.elements.port.placeholder = driver === 'pgsql' ? '5432' : server ? '1433' : oracle ? '1521' : '3306';
        form.querySelectorAll('[data-network]').forEach(label => {
            label.hidden = sqlite;
            label.querySelectorAll('input, select').forEach(input => input.disabled = sqlite);
        });
        const auth = document.querySelector('#erd-auth-mode');
        auth.hidden = !cloud;
        form.elements.auth_mode.disabled = !cloud;
        if (!cloud) {
            if (form.elements.auth_mode.value === 'iam') form.elements.password.value = '';
            form.elements.auth_mode.value = 'password';
        }
        document.querySelector('#erd-sqlite-upload').hidden = !sqlite;
        form.elements.sqlite_file.disabled = !sqlite;
        form.elements.sqlite_file.required = sqlite;
        if (!sqlite) form.elements.sqlite_file.value = '';
        document.querySelector('#erd-browse-databases').hidden = sqlite || oracle;
        document.querySelector('#erd-oracle-help').hidden = !oracle;
        document.querySelector('#erd-database-label').textContent = oracle ? 'Service name / PDB' : 'Database';
        document.querySelector('#erd-tables-step').textContent = sqlite ? '02' : '03';
        document.querySelector('#erd-project-step').textContent = sqlite ? '03' : '04';
        const security = document.querySelector('#erd-security-section');
        security.hidden = sqlite;
        security.disabled = sqlite;
        const verifiedOnly = driver === 'aurora-mysql' || form.elements.auth_mode.value === 'iam';
        tls.querySelector('[data-postgres]').disabled = verifiedOnly || !['pgsql', 'sqlsrv'].includes(driver);
        tls.querySelector('option[value=disabled]').disabled = verifiedOnly;
        tls.querySelector('[data-cloud]').disabled = !cloud;
        tls.querySelectorAll('[data-client-tls]').forEach(option => option.disabled = server || oracle);
        if (tls.selectedOptions[0].disabled) tls.value = 'verify';
        form.querySelectorAll('[data-tls]').forEach(label => {
            const enabled = !sqlite && !server && label.dataset.tls.split(' ').includes(tls.value);
            label.hidden = !enabled;
            const input = label.querySelector('input');
            input.disabled = !enabled;
            input.required = enabled;
            if (!enabled) input.value = '';
        });
        warning.hidden = sqlite || !['disabled', 'require'].includes(tls.value);
        warning.textContent = tls.value === 'disabled' ? 'Credentials and metadata will travel without encryption. Use only on a trusted local network.' : 'Traffic is encrypted, but the server identity is not verified.';
    };
    const tablePicker = document.querySelector('#erd-table-picker');
    const tableOptions = document.querySelector('#erd-table-options');
    const tableSearch = document.querySelector('#erd-table-search');
    const tableCount = document.querySelector('#erd-table-count');
    const countTables = () => {
        const total = tableOptions.querySelectorAll('input').length;
        const count = tableOptions.querySelectorAll('input:checked').length;
        tableCount.textContent = total ? `${count} of ${total} selected` : '';
    };
    const resetTables = () => { tableOptions.replaceChildren(); tablePicker.hidden = true; tableSearch.value = ''; tableCount.textContent = ''; };
    const renderTables = names => {
        resetTables();
        for (const name of names) {
            const label = document.createElement('label'); label.dataset.tableName = name;
            const checkbox = document.createElement('input'); checkbox.type = 'checkbox'; checkbox.name = 'tables[]'; checkbox.value = name;
            const title = document.createElement('span'); title.textContent = name;
            label.append(checkbox, title); tableOptions.append(label);
        }
        tablePicker.hidden = false; form.querySelector('[name=table_scope][value=selected]').checked = true; countTables();
    };
    tableOptions.addEventListener('change', countTables);
    tableSearch.addEventListener('input', () => { for (const label of tableOptions.children) label.hidden = !label.dataset.tableName.toLowerCase().includes(tableSearch.value.toLowerCase()); });
    document.querySelector('#erd-table-select-matches').addEventListener('click', () => { for (const label of tableOptions.children) if (!label.hidden) label.querySelector('input').checked = true; countTables(); });
    document.querySelector('#erd-table-clear').addEventListener('click', () => { tableOptions.querySelectorAll('input').forEach(input => input.checked = false); countTables(); });
    for (const name of ['driver', 'host', 'port', 'database', 'username', 'password', 'tls', 'auth_mode', 'hide_laravel', 'sqlite_file']) form.elements[name].addEventListener('change', resetTables);
    const clear = () => { form.reset(); status.hidden = true; resetTables(); updateTls(); };
    document.querySelector('#erd-clear-connection').addEventListener('click', clear);
    document.querySelector('#erd-connect-theme').addEventListener('click', () => window.setErdTheme(document.documentElement.classList.contains('dark') ? 'light' : 'dark'));
    form.elements.driver.addEventListener('change', updateTls);
    tls.addEventListener('change', updateTls);
    form.elements.auth_mode.addEventListener('change', updateTls);
    window.addEventListener('pagehide', clear);
    updateTls();
    picker.addEventListener('close', () => {
        if (picker.returnValue === 'select') { form.elements.database.value = databases.value; resetTables(); form.elements.database.focus(); }
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (pending) return;
        const action = event.submitter?.value ?? 'test';
        for (const field of ['name', 'database']) {
            const input = form.elements[field];
            input.setCustomValidity((action === 'import' || (action === 'tables' && field === 'database')) && (field !== 'database' || form.elements.driver.value !== 'sqlite') && !input.value.trim() ? (field === 'name' ? 'Enter a project name.' : 'Enter a database name or browse databases first.') : '');
            if (!input.reportValidity()) { input.addEventListener('input', () => input.setCustomValidity(''), { once: true }); return; }
        }
        if (action === 'import' && form.elements.table_scope.value === 'selected' && !tableOptions.querySelector('input:checked')) {
            status.hidden = false; status.dataset.state = 'error'; status.textContent = 'Load the table list and choose at least one table.'; return;
        }
        if (!form.reportValidity()) return;
        const body = new FormData(form);
        body.set('action', action);
        const buttons = form.querySelectorAll('button');
        pending = true;
        form.setAttribute('aria-busy', 'true');
        buttons.forEach(button => button.disabled = true);
        status.hidden = false;
        status.dataset.state = 'pending';
        status.textContent = action === 'import' ? 'Reading schema metadata…' : 'Connecting…';
        try {
            const response = await fetch(form.action, { method: 'POST', body, cache: 'no-store', headers: { Accept: 'application/json' } });
            const result = await response.json();
            status.dataset.state = response.ok ? 'success' : 'error';
            status.textContent = result.error ?? result.message ?? (response.ok ? '' : 'The request failed.');
            if (result.tables) { renderTables(result.tables); status.textContent = result.tables.length ? `${result.tables.length} tables found. Choose the tables to open first.` : 'No tables were found.'; }
            if (result.databases?.length) {
                databases.replaceChildren(...result.databases.map(name => new Option(name, name)));
                status.textContent = `${result.databases.length} databases found. Choose one to continue.`;
                picker.returnValue = '';
                picker.showModal();
            } else if (result.databases) status.textContent = 'No accessible databases were found.';
            if (result.redirect) { clear(); window.location.assign(result.redirect); }
        } catch {
            status.dataset.state = 'error';
            status.textContent = 'The request failed. Check your network and try again. If your session expired, reload this page.';
        } finally {
            pending = false;
            form.removeAttribute('aria-busy');
            buttons.forEach(button => button.disabled = false);
        }
    });
})();
</script>
@endcomponent
