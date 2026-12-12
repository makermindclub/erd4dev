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
                            <select name="driver"><option value="pgsql">PostgreSQL</option><option value="mysql">MySQL / MariaDB</option></select>
                        </label>
                        <label class="er-connect-field">Port <input name="port" type="number" min="1" max="65535" placeholder="5432"><small>Leave blank to use the engine default.</small></label>
                        <label class="er-connect-field er-connect-wide">Host or IP <input name="host" required maxlength="253" placeholder="db.example.com" spellcheck="false" autocapitalize="none"><small>The address must be reachable from this container.</small></label>
                        <label class="er-connect-field">Username <input name="username" required maxlength="128" spellcheck="false" autocapitalize="none"></label>
                        <label class="er-connect-field">Password or IAM token <input name="password" type="password" maxlength="16384" autocomplete="off"><small>Kept in this form only until you leave or clear it.</small></label>
                        <label class="er-connect-field er-connect-wide">Database <input name="database" maxlength="128" placeholder="app_database" spellcheck="false"><small>Enter a name, or browse databases accessible to this account. PostgreSQL browses through “postgres” when this is blank.</small></label>
                    </div>
                    <div class="er-connect-tools"><button type="submit" value="test">Test connection</button><button type="submit" value="list">Browse databases</button></div>
                </fieldset>
                <fieldset class="er-connect-section">
                    <legend><span>02</span> Transport security</legend>
                    <label class="er-connect-field">TLS mode
                        <select name="tls">
                            <option value="verify">Verify server identity · system CA</option>
                            <option value="custom">Verify server identity · custom CA</option>
                            <option value="mutual">Mutual TLS · CA + client certificate</option>
                            <option value="require" data-postgres>Require encryption · no identity verification</option>
                            <option value="disabled">Disabled · unencrypted connection</option>
                        </select>
                        <small>For verified TLS, use the hostname on the server certificate.</small>
                    </label>
                    <p id="erd-tls-warning" class="er-connect-warning" hidden></p>
                    <div class="er-connect-grid">
                        <label class="er-connect-field er-connect-wide" data-tls="custom mutual">CA certificate (PEM) <input name="ca" type="file" accept=".pem,.crt,.cer"><small>Maximum 64 KB per file.</small></label>
                        <label class="er-connect-field" data-tls="mutual">Client certificate (PEM) <input name="cert" type="file" accept=".pem,.crt,.cer"></label>
                        <label class="er-connect-field" data-tls="mutual">Client private key (PEM) <input name="key" type="file" accept=".pem,.key"><small>Upload an unencrypted PEM key.</small></label>
                    </div>
                </fieldset>
                <fieldset class="er-connect-section">
                    <legend><span>03</span> Your imported project</legend>
                    <label class="er-connect-field">Project name <input name="name" maxlength="120" placeholder="E.g. application schema"></label>
                    <label class="er-connect-toggle"><input type="checkbox" name="hide_laravel" value="1" checked><span><strong>Hide Laravel internal tables</strong><small>Keep application tables, including users. Omit cache, jobs and sessions.</small></span></label>
                </fieldset>
                <div id="erd-connection-status" class="er-connect-status" role="status" aria-live="polite" tabindex="-1" hidden></div>
                <footer class="er-connect-actions"><button type="button" id="erd-clear-connection">Clear form</button><button type="submit" value="import" class="er-connect-primary">Import schema →</button></footer>
            </form>
            <aside class="er-connect-aside">
                <div><span class="er-connect-badge">ONE-TIME CONNECTION</span><h2>Your credentials stay temporary.</h2><p>Credentials are used for each request, then discarded by the server. Passwords and private keys are never saved in diagrams.</p><p>Uploaded TLS files are restricted to the server process and deleted after the operation.</p></div>
                <div><h2>Connecting to AWS RDS?</h2><p>Use your RDS endpoint and database username. Paste a freshly generated IAM authentication token in the password field, or use your database password.</p><p>For RDS certificates, select custom CA and upload the appropriate AWS CA bundle. AWS account access keys are not database credentials.</p><a href="https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/UsingWithRDS.IAMDBAuth.Connecting.html" target="_blank" rel="noreferrer">AWS connection guide ↗</a></div>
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
    const updateTls = () => {
        const postgres = form.elements.driver.value === 'pgsql';
        form.elements.port.placeholder = postgres ? '5432' : '3306';
        tls.querySelector('[data-postgres]').disabled = !postgres;
        if (!postgres && tls.value === 'require') tls.value = 'verify';
        form.querySelectorAll('[data-tls]').forEach(label => {
            const enabled = label.dataset.tls.split(' ').includes(tls.value);
            label.hidden = !enabled;
            const input = label.querySelector('input');
            input.disabled = !enabled;
            input.required = enabled;
            if (!enabled) input.value = '';
        });
        warning.hidden = !['disabled', 'require'].includes(tls.value);
        warning.textContent = tls.value === 'disabled' ? 'Credentials and metadata will travel without encryption. Use only on a trusted local network.' : 'Traffic is encrypted, but the server identity is not verified.';
    };
    const clear = () => { form.reset(); status.hidden = true; updateTls(); };
    document.querySelector('#erd-clear-connection').addEventListener('click', clear);
    document.querySelector('#erd-connect-theme').addEventListener('click', () => window.setErdTheme(document.documentElement.classList.contains('dark') ? 'light' : 'dark'));
    form.elements.driver.addEventListener('change', updateTls);
    tls.addEventListener('change', updateTls);
    window.addEventListener('pagehide', clear);
    updateTls();
    picker.addEventListener('close', () => {
        if (picker.returnValue === 'select') { form.elements.database.value = databases.value; form.elements.database.focus(); }
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (pending) return;
        const action = event.submitter?.value ?? 'test';
        for (const field of ['name', 'database']) {
            const input = form.elements[field];
            input.setCustomValidity(action === 'import' && !input.value.trim() ? (field === 'name' ? 'Enter a project name.' : 'Enter a database name or browse databases first.') : '');
            if (!input.reportValidity()) { input.addEventListener('input', () => input.setCustomValidity(''), { once: true }); return; }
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
