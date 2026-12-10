@component("erd::layouts.app", ["title" => "One-time database connection"])
    <main class="er-import-modal">
        <p><a href="{{ route('erd.dashboard') }}">Back to projects</a></p>
        <h1>One-time database connection</h1>
        <p>Only schema metadata is imported. Connection credentials are discarded after each request.</p>

        <form id="erd-connection" action="{{ route('erd.import.database.store') }}" method="post" enctype="multipart/form-data">
            @csrf
            <label class="er-import-field">Project name <input name="name" maxlength="120"></label>
            <label class="er-import-field">Driver
                <select name="driver">
                    <option value="pgsql">PostgreSQL</option>
                    <option value="mysql">MySQL / MariaDB</option>
                </select>
            </label>
            <label class="er-import-field">Host or IP <input name="host" required maxlength="253"></label>
            <label class="er-import-field">Port <input name="port" type="number" min="1" max="65535" placeholder="Driver default"></label>
            <label class="er-import-field">Username <input name="username" required maxlength="128"></label>
            <label class="er-import-field">Password <input name="password" type="password" autocomplete="off"></label>
            <label class="er-import-field">Database <input name="database" maxlength="128" placeholder="Leave blank to browse"></label>

            <fieldset id="erd-tls-options">
                <legend>PostgreSQL transport security</legend>
                <label class="er-import-field">TLS mode
                    <select name="tls">
                        <option value="require">Require TLS (without hostname verification)</option>
                        <option value="custom">Verify hostname with custom CA</option>
                        <option value="mutual">Mutual TLS with custom CA</option>
                        <option value="disabled">Disable TLS</option>
                    </select>
                </label>
                <label class="er-import-field" data-tls="custom mutual">CA certificate (PEM) <input name="ca" type="file"></label>
                <label class="er-import-field" data-tls="mutual">Client certificate (PEM) <input name="cert" type="file"></label>
                <label class="er-import-field" data-tls="mutual">Client private key (PEM) <input name="key" type="file"></label>
            </fieldset>

            <label><input type="checkbox" name="hide_laravel" value="1" checked> Hide Laravel internal tables (keep users)</label>

            <button type="submit" value="test">Test connection</button>
            <button type="submit" value="list">Browse databases</button>
            <button type="submit" value="import">Import schema</button>
            <p id="erd-connection-status" role="status"></p>
        </form>

        <dialog id="erd-database-picker" aria-labelledby="erd-database-picker-title">
            <form method="dialog">
                <h2 id="erd-database-picker-title">Select a database</h2>
                <label>Database <select required></select></label>
                <button value="select">Use database</button>
                <button value="cancel" formnovalidate>Cancel</button>
            </form>
        </dialog>
    </main>
    <script>
        (() => {
            const form = document.querySelector('#erd-connection');
            const status = document.querySelector('#erd-connection-status');
            const picker = document.querySelector('#erd-database-picker');
            const databases = picker.querySelector('select');
            const tls = form.elements.tls;

            const updateTls = () => {
                const postgres = form.elements.driver.value === 'pgsql';
                const options = document.querySelector('#erd-tls-options');
                options.hidden = !postgres;
                options.disabled = !postgres;
                options.querySelectorAll('[data-tls]').forEach(label => {
                    const enabled = postgres && label.dataset.tls.split(' ').includes(tls.value);
                    label.hidden = !enabled;
                    const input = label.querySelector('input');
                    input.disabled = !enabled;
                    if (!enabled) input.value = '';
                });
            };

            form.elements.driver.addEventListener('change', updateTls);
            tls.addEventListener('change', updateTls);
            updateTls();

            picker.addEventListener('close', () => {
                if (picker.returnValue === 'select') form.elements.database.value = databases.value;
            });

            form.addEventListener('submit', async event => {
                event.preventDefault();
                const buttons = form.querySelectorAll('button');
                const action = event.submitter?.value ?? 'test';
                const body = new FormData(form);
                body.set('action', action === 'import' && !form.elements.database.value.trim() ? 'list' : action);
                if (form.elements.driver.value === 'mysql') body.set('tls', 'disabled');

                buttons.forEach(button => button.disabled = true);
                status.textContent = 'Connecting…';
                try {
                    const response = await fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json' } });
                    const result = await response.json();
                    status.textContent = result.error ?? result.message ?? '';
                    if (result.databases?.length) {
                        databases.replaceChildren(...result.databases.map(name => new Option(name, name)));
                        picker.returnValue = '';
                        picker.showModal();
                    } else if (result.databases) {
                        status.textContent = 'No accessible databases were found.';
                    }
                    if (result.redirect) {
                        form.reset();
                        window.location.assign(result.redirect);
                    } else if (!response.ok && !result.error) {
                        status.textContent = 'The request failed.';
                    }
                } catch {
                    status.textContent = 'The request failed.';
                } finally {
                    buttons.forEach(button => button.disabled = false);
                }
            });
        })();
    </script>
@endcomponent
