<p align="center">
  <a href="https://github.com/makermindclub/erd4dev">
    <img src="https://raw.githubusercontent.com/makermindclub/erd4dev/main/erd4dev-logo.jpeg" alt="ERD4Dev — database modeling for Laravel" width="200" height="200">
  </a>
</p>

# ERD4Dev

[![Packagist: makermind/erd4dev](https://img.shields.io/badge/Packagist-makermind%2Ferd4dev-F28D1A?style=flat-square)](https://packagist.org/packages/makermind/erd4dev)
[![Total Downloads](https://img.shields.io/packagist/dt/makermind/erd4dev.svg?style=flat-square)](https://packagist.org/packages/makermind/erd4dev)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square)](https://www.php.net/)
[![Laravel](https://img.shields.io/badge/Laravel-12%2B-FF2D20?style=flat-square)](https://laravel.com/)
[![Livewire](https://img.shields.io/badge/Livewire-4.3%2B-FB70A9?style=flat-square)](https://livewire.laravel.com/)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue?style=flat-square)](https://github.com/makermindclub/erd4dev/blob/main/LICENSE)

Visual database modeling for [Laravel](https://laravel.com/), built with [Livewire](https://livewire.laravel.com/) and [WireFlow](https://github.com/getartisanflow/wireflow). Design entity-relationship diagrams, convert them into relational models, and export SQL or [Laravel Shift Blueprint](https://blueprint.laravelshift.com/docs/) drafts directly from your application.

ERD4Dev is an open-source Composer package maintained by [Makermind](https://github.com/makermindclub) and developed in the [erd4dev repository](https://github.com/makermindclub/erd4dev).

[Installation](#installation) · [Access control](#access-through-the-application-server) · [Modeling and importing](#modeling-and-importing) · [Blueprint drafts](#blueprint-drafts)

## Features

- Design ER diagrams and generate linked relational models.
- Import and export diagram JSON, import SQL, or read the current database connection schema metadata.
- Edit tables, columns, keys and relationships on a visual canvas.
- Export SQL, diagram images and drafts for [Laravel Shift Blueprint](https://blueprint.laravelshift.com/docs/).

## Requirements

| Dependency | Version |
| --- | --- |
| PHP | 8.3+ |
| Laravel | 12+ |
| Livewire | 4.3+ |

Composer package: `makermind/erd4dev`. PHP namespace: `Makermind\Erd4dev`.

## Installation

Install from [Packagist](https://packagist.org/packages/makermind/erd4dev) in your Laravel application. ERD4Dev uses [WireFlow](https://github.com/getartisanflow/wireflow) exactly at its published version `0.2.4-alpha`:

```bash
composer require --dev makermind/erd4dev getartisanflow/wireflow:0.2.4-alpha
```

Tagged releases are published automatically after tests pass on `main`. Composer selects the latest compatible release. To follow unreleased development code instead, use `makermind/erd4dev:dev-main`.

The WireFlow argument explicitly allows its alpha release in the consuming application. Replace any existing `^0.1.2@alpha` requirement in the application; it conflicts with `0.2.4-alpha`.

Open `/erd` at the address and port already used by your application (for example, `http://localhost:8000/erd`). The package is discovered by Laravel automatically. No additional server, restart, Vite, asset publication or installation command is needed for normal local use.

`erd:install` remains an optional command to publish compiled assets and the package migration. Its `--migrate` flag runs **all pending application migrations**. Outside the local environment, publish and run the migration explicitly. Existing route caches must be regenerated after installing a package; persistent application workers need to load the new code as usual.

## Access through the application server

ERD4Dev has no user accounts or per-user diagram ownership. Outside the `local` environment, its middleware requires the host application to authorize the `erd.access` Laravel Gate before allowing access to the editor, including Livewire updates. This is an access check for the entire shared workspace; it does not provide user management. Local development does not require configuring this Gate.

To publish the optional package configuration:

```bash
php artisan vendor:publish --tag=erd-config
```

Configuration controls the domain, middleware and storage table. The `/erd` prefix is fixed to avoid occupying the application root or its other routes. Routes use `erd.` names and views use `erd::`. The default storage table is `erd_diagrams`. Diagrams form a shared workspace without per-user or tenant isolation.

## Modeling and importing

JSON import automatically detects ER diagrams and relational models exported by the editor, preserving their structure and opening the appropriate board. Invalid references are rejected before creating a project. JSON files are limited to 2 MB. Relational JSON and SQL files open a table-selection step after parsing: search, select all or a subset, and optionally save the initial group before creating the project. Unselected tables stay in the saved model and can be revealed later from the canvas. ER JSON keeps the existing conceptual import flow.

Start with an ER model and generate a linked relational model, or import SQL/database metadata directly into an independent editable relational board. Structural changes to linked models belong in the ER source.

SQL is parsed as text and never executed. In Composer installations, database import uses the host Laravel default connection from `config/database.php`, including its existing `.env`, URL, TLS and credentials. No credentials form or connection selector is shown for this single connection. To expose additional configured connections, publish `erd-config` and set `import_connections` in `config/erd.php` to an explicit array of connection names. Only those names with a database or URL configured are offered; credentials are never sent to the browser. `package.json` builds frontend assets and does not configure database access. Database import reads schema metadata only. Supported Laravel native drivers (SQLite, MySQL/MariaDB, PostgreSQL and SQL Server). SQLite, PostgreSQL and MariaDB have been exercised against real databases. MySQL 8.0, SQL Server 2022 and Oracle Free 23 have also been exercised against local database fixtures.

MySQL/MariaDB snapshots are restricted to the selected connection database before applying the 250-table limit. Database imports keep tables and columns when an FK cannot be represented: a missing/external table or column, a destination without a complete primary/unique key, or an overlapping reference is omitted with a specific warning. They never invent uniqueness or modify source records. Saved warnings appear in **Notices**, beside **Relational model** in the header. This popup also shows model origin and any pending ER changes, leaving the canvas clear. SQL file imports remain strict and reject incompatible references.

Snapshots contain tables, columns, primary/unique keys and foreign keys. Data, defaults, checks, views, routines, ordinary indexes, collations and referential actions are outside the diagram representation. Unsupported structures are reported. Editing a snapshot changes only the saved diagram, never the source tables or records. Diagram records themselves use the host application's configured storage database.

On imported boards, **New table** creates a table with an id primary key. Rename tables and columns, add/remove columns, and set PK/UNIQUE keys directly on the canvas. Column types, sizes, enums and nullability are editable in their rows. Enum values retain embedded commas, spaces, empty strings and zero values.

**Relationships** links FK columns, including composite and recursive references. Cardinality follows uniqueness and nullability: a unique source key produces 1:1, otherwise N:1; nullable columns allow optional references. Changes that invalidate referenced keys are rejected.

The header places the database selector on the left, model tabs in the center and actions on the right. New table and Relationships are adjacent. Smaller screens keep a single toolbar row and expose secondary actions through **More**. SQL, Blueprint draft and image exports are in More on all screen sizes.

In an existing relational project, choose **More → Hide Laravel tables** to hide or show framework tables on the board. This preference is saved with the project and also controls which tables appear in SQL and JSON exports. Database imports also offer **Hide Laravel internal tables** (enabled by default) to omit them before the project is created. Both controls preserve `users`. Blueprint drafts always omit Laravel internals, regardless of these settings or import format. `users` remains in SQL, JSON and Blueprint output and can be edited freely, so keep its schema synchronized with the application's authentication database.

Public ER examples include only features configurable in the current interface. Readers retain compatibility with legacy diagrams and previously generated SQL headers. Existing user-authored names and saved diagram contents are not translated automatically.

## Blueprint drafts

Choose **More → Generate Blueprint draft**. Each click saves a new file in the consumer project's root:

```text
blueprints/draft-{diagram-id}-{YYYYMMDD}-{HHMMSSmicroseconds}.yaml
```

Exclusive file creation prevents overwrites; collisions receive a suffix. Commit the `blueprints/` directory to version control. Drafts contain the current saved board without credentials or database records.

The result appears in a dismissible dialog with collapsed warnings and a copyable command. Reopen it through **More → Last draft** without generating another file. After review:

```bash
php artisan blueprint:build blueprints/draft-42-20261103-123456123456.yaml --only=models,migrations
```

The [Laravel Shift Blueprint](https://blueprint.laravelshift.com/docs/) dependency is included. Generating a draft only writes YAML. It does not automatically generate PHP files or run migrations. Database configuration, review and migration execution remain the user's responsibility. Drafts describe full schemas, not migration diffs against existing tables.

Actual table names are preserved in `meta.table`. Missing id/timestamp columns are not implicitly added. Composite PK/UNIQUE keys are represented as indexes. Composite FKs and cross-schema references retain their columns but omit constraints that Blueprint cannot faithfully represent, with explicit warnings. Composite or nonstandard primary keys require reviewing the Eloquent model.

Reserved Blueprint names, incompatible identifiers, unsupported custom types and unrepresentable enums block draft generation with an explanation; partial drafts are not saved.

## Development

Run package integration tests from this repository root:

```bash
composer install
composer test
```

The package's development configuration accepts alpha dependencies and prefers stable versions. Consuming applications must still explicitly accept the WireFlow alpha release as shown above; dependency stability settings are not inherited.

Include the compiled `dist/erd.js` and `dist/erd.css` in releases; consumers do not need Node.js or a frontend build.

### Published Docker images (GHCR)

The **Test and release** workflow publishes `ghcr.io/makermindclub/erd4dev:develop` after tests and a standalone-container persistence check pass on `develop`. Releases on `main` publish `:latest`, the release tag (for example `:v0.3.0`), and a commit tag. Images support Linux AMD64 and ARM64. A tag becomes available only after its publication job completes.

The package owner must set the container package visibility to **Public** in its GitHub package settings once after first publication. Public packages can be pulled without a GitHub login. GitHub currently provides free GHCR storage and bandwidth; this distributes the image, while the machine running it is supplied by the user. See [GitHub Packages billing](https://docs.github.com/en/billing/concepts/product-billing/github-packages).

```bash
docker run -d --name erd4dev \
  -p 127.0.0.1:8080:8000 \
  -v erd4dev-data:/var/lib/erd4dev \
  -v erd4dev-blueprints:/app/blueprints \
  ghcr.io/makermindclub/erd4dev:develop
```

Open `http://localhost:8080/erd`. No checkout, Composer installation, database server, or manual migrations are needed. The data volume preserves diagrams and a randomly generated installation key across container replacements; the Blueprint volume preserves generated drafts. Back up both volumes. `APP_KEY` can also be supplied explicitly.

This image runs the shared editor in Laravel's local environment with debug output disabled and the PHP development server. It has no login or per-user isolation. The command binds to localhost; remote access should pass through an authenticated proxy or SSH tunnel.

To build and verify locally:

```bash
docker build -f demo/Dockerfile -t erd4dev:local .
sh tests/docker-smoke.sh erd4dev:local
```

### Rendering large diagrams in batches

ER and relational canvases reveal their initial node DOM across animation frames, with a visible progress counter and an 80 ms pause after every ten nodes during loading. The complete graph remains in WireFlow and Livewire throughout loading: the renderer never removes unrendered tables from the model. Subsequent additions render normally. Pending frames and pauses are cancelled when the canvas is destroyed.

Set `node_render_batch_size` in `config/erd.php` to tune nodes per frame (default **2**). Use `0` for a single render when comparing performance. This spreads the initial node rendering work; it does not reduce database import time, snapshot size, or the final DOM size.

Relational boards with at least 40 tables skip painting elements outside the viewport and its rendering margin. Image exports capture the full diagram on a separate canvas.

Relational boards with 40 or more tables mount detailed column editors only near the visible area. At zoom levels below 45%, lightweight table cards keep the overview responsive. Focused fields and tables being dragged stay mounted. All tables and foreign keys remain in the model and in SQL, JSON and image exports. The relationship editor is rendered when opened.

Dropping a table saves its coordinates without rendering the board again. Only the moved node is acknowledged; if crossing another table changes a relationship's handles or label, only those connected edges are patched. Package JS/CSS URLs include a content hash so a page reload fetches updated assets after deployment.

To check real pointer dragging, saved positions, editor visibility and offscreen-table editing against disposable fixtures:

```bash
EXPECT_INCREMENTAL=1 node tests/browser/drag-benchmark.mjs http://localhost:8080/erd/boards/relational/ID 100
node tests/browser/large-board-check.mjs http://localhost:8080/erd/boards/relational/ID
```

Create repeatable, synthetic delivery-domain diagram fixtures in a disposable host application:

```bash
php artisan erd:seed-performance --tables=10,20,30,100 --columns=12
# Inside a running published container:
docker exec erd4dev php artisan erd:seed-performance
```

The command creates diagram records, never domain tables or customer/order records. It prints board URLs and reuses existing diagrams with the same fixture names; it does not overwrite them. These fixtures are synthetic and do not contain the Bee Delivery database schema or records.

The browser benchmark records complete-load time, long tasks, frame gaps, visible-node counts and snapshot bytes. With Playwright and Chromium installed:

```bash
npm ci
npx playwright install chromium
node tests/browser/render-benchmark.mjs http://localhost:8080/erd/boards/relational/ID 30
CHECK_EDITING=1 node tests/browser/render-benchmark.mjs http://localhost:8080/erd/boards/relational/ID 30
CHECK_PAN=1 CHECK_IMAGE=1 node tests/browser/render-benchmark.mjs http://localhost:8080/erd/boards/relational/ID 60
```

Optional `CHROME_BIN` and `PLAYWRIGHT_MODULE` environment variables select an existing browser and Playwright installation. `CHECK_EDITING=1` also renames/restores a table, checks SQL export includes every table, and reloads the saved diagram. Use disposable fixtures for this check.

An indicative Chromium run on 2026-12-08 with 30 tables, 12 columns each, and 29 foreign keys measured:

| Initial rendering | Largest long task | Complete load | Snapshot |
| --- | --- | --- | --- |
| Single render | 8,478 ms | 12,172 ms | 94,481 bytes |
| 10 nodes per frame | 3,238 ms | 10,659 ms | 94,481 bytes |
| 2 nodes per frame | 881 ms | 11,064 ms | 94,481 bytes |

These are individual local runs, not guaranteed timings. The main gain is shorter uninterrupted pauses, while the same complete model is rendered. The 100-table fixture is available for heavier profiling; it is not covered by these timing results.

To rebuild distributed assets after source changes:

```bash
composer install
npm ci
npm run build
```

### One-time database import

In Docker standalone mode, **Database** opens a dedicated one-time connection page. The diagram storage database is not offered as an import source. Choose a database engine, a reachable host/IP, port and database credentials. SQLite uses a temporary database-file upload instead of network credentials. Oracle requires a service/PDB name and imports only the connected user’s current schema. **Test connection** checks access; **Browse databases** lists up to 250 visible databases without creating a project. PostgreSQL uses `postgres` for discovery when the database is blank; enter an accessible database if your account cannot connect there. Enter a database and project name. To start with a smaller canvas, choose **Selected tables**, load the table list, and select the tables you need; you can also name this selection as a group. Then choose **Import schema**.

PostgreSQL and MySQL/MariaDB support verified TLS using the Docker system CA bundle, a custom PEM CA bundle, or mutual TLS with client certificate and unencrypted private key. Verification checks the server identity; use the hostname on the certificate. PostgreSQL also offers encryption without identity verification. Unencrypted transport is an explicit option with a warning. MySQL imports verify that TLS was actually negotiated before proceeding.

The Docker image includes these client drivers (database servers are not bundled):

| Database | Client | Standalone connection |
| --- | --- | --- |
| PostgreSQL | PDO PostgreSQL | Host/port, password or IAM token, TLS |
| MySQL / MariaDB | PDO MySQL + mysqlnd | Separate engine options; verified TLS and certificates |
| AWS Aurora MySQL | PDO MySQL + mysqlnd | Verified TLS is mandatory; bundled AWS RDS CAs or custom CA |
| SQL Server / Azure SQL | PDO SQLSRV 5.13.3 + Microsoft ODBC 18 | Port 1433 by default; system CA verification, explicit unverified encryption, or disabled encryption |
| SQLite | PDO SQLite | Upload a consistent backup, up to 50 MB; read-only metadata import |
| Oracle | OCI8 3.4.1 + Instant Client 23.26.4 + Laravel OCI8 | Service/PDB name, port 1521 by default; TCP or verified TCPS |

SQL Server private CAs must be installed in the container’s system trust store. Oracle TCPS uses the system trust store by default; for private CAs or mutual TLS, mount an auto-login Oracle wallet read-only and set `ERD_ORACLE_WALLET` to its directory. Oracle uses a dedicated reader for tables, column lengths and numeric precision, PK/UNIQUE keys and composite FKs through dictionary views with bound owner/table parameters. It uses USER_* views for the connected user’s own schema to avoid the cost of broad ALL_* visibility joins, with an ALL_* fallback for another accessible current schema. Unbounded/negative-scale NUMBER, timestamps and other specialized types are preserved as custom types. Oracle service discovery and arbitrary TNS descriptors are not exposed in the form. Composer hosts need OCI8 plus `yajra/laravel-oci8:^12.11.3` for Oracle on Laravel 12; this dependency is installed in the Docker host and remains optional for the library.

SQLite uploads include the database file’s records in transit, so use HTTPS and a trusted administrative host. The temporary copy uses permission `0600`, is opened with SQLite read-only flags plus `query_only` and `trusted_schema=OFF`, and is deleted after each operation. Only metadata is persisted in a diagram; uploads cannot select arbitrary paths on the server. Files above 50 MB are rejected; image PHP upload limits match the form. A backup must include all relevant WAL changes before uploading.

Microsoft ODBC and Oracle Instant Client retain their vendor licenses in the image, separate from this project’s MIT license. Building the image accepts Microsoft’s ODBC EULA; Oracle client archives are pinned and verified against published SHA-256 values for AMD64 and ARM64.

The server discards credentials after each request. Uploaded PEM files (64 KB maximum each) are copied with `0600` permissions and deleted on success or failure; connections are purged. Credentials are not saved to diagrams, Laravel config, sessions, browser storage or application error messages. While working, the password stays in the form so testing, browsing and importing can use it again. **Clear form** or leaving the page removes it. Responses use `Cache-Control: no-store`. Imported diagrams contain schema metadata and the database name, never passwords or TLS materials.

For Aurora MySQL, choose the dedicated profile and use the cluster or reader endpoint. It uses the standard MySQL protocol; no Aurora-specific PHP driver is required ([AWS connection documentation](https://docs.aws.amazon.com/AmazonRDS/latest/AuroraUserGuide/Aurora.Connecting.html)). The image’s mysqlnd includes `mysql_clear_password` for IAM authentication and `caching_sha2_password` for modern password authentication. **AWS RDS CA bundle** verifies the certificate chain using the bundled public AWS CAs; custom PEM CA upload is also available. The client checks the hostname/SAN, not only the certificate chain. IAM mode requires verified TLS and accepts a freshly generated token as the password without truncating it (maximum 16 KB). Tests cover configuration, long-token forwarding, and local MySQL TLS with a SAN different from its CN plus rejection of the wrong hostname. These checks do not constitute authentication against a live Aurora cluster.

Generate IAM tokens outside ERD4Dev and select **AWS IAM token** authentication. Tokens expire for new authentication after 15 minutes and require TLS; see the [AWS IAM connection guide](https://docs.aws.amazon.com/AmazonRDS/latest/AuroraUserGuide/UsingWithRDS.IAMDBAuth.Connecting.html). ERD4Dev does not fetch Secrets Manager values or generate/sign IAM tokens, and never asks for AWS account access keys. Private endpoints need network access from the container, such as a VPN or host-managed tunnel.

`ERD_AD_HOC_IMPORT=true` (or `erd.ad_hoc_import`) explicitly enables standalone mode. Composer installations leave it disabled and inherit the host configuration; enabling it switches their database import flow to one-time connections too. This is an administrative tool that can connect to hosts reachable by its server. Docker Compose binds to localhost and disables debug output. For remote use, put it behind HTTPS and authenticated access; outside `local`, the package requires the host's `erd.access` gate.

The browser regression check exercises standalone navigation, both themes, widths from 320 to 1440 px, TLS field visibility and credential clearing:

```bash
node tests/browser/connection-import-check.mjs http://localhost:8080
```

Use `CHROME_BIN` for an existing Chromium binary. Optional `ERD_QA_COMPOSER_URL` also checks the package modal on a host with standalone mode disabled. For disposable database fixtures, set `ERD_QA_PG_HOST` and/or `ERD_QA_MYSQL_HOST`, `ERD_QA_PASSWORD`, and optionally `ERD_QA_CA` (a self-signed test CA PEM path). Fixtures must contain a `sample` database and a `customers` table. These tests create imported projects and expect test-only `postgres`/`root` accounts; never point them at a production workspace.

For the multi-database regression, `python3 tests/Fixtures/mysql-import-regression.py` prints SQL for a **disposable MySQL 8.0 server only**. It creates `bee_entregame` and `beetesting` with 191 tables each, including missing/non-unique FK targets. After loading that fixture, run `tests/browser/database-import-regression.mjs HOST_URL` with `ERD_QA_MYSQL_HOST`, `ERD_QA_PASSWORD_FILE` (or `ERD_QA_PASSWORD`) and optional `CHROME_BIN`. The check imports the selected schema, asserts 191 tables / 2876 columns / 76 links / 3 FK omission warnings, and verifies notes and canvas layout in both themes.

`node tests/browser/database-drivers-check.mjs HOST_URL` checks all engine-specific forms and responsive themes. Optional disposable fixtures are enabled with `ERD_QA_SQLSERVER_HOST`, `ERD_QA_ORACLE_HOST` (plus `ERD_QA_ORACLE_USER` / `ERD_QA_ORACLE_SERVICE` if needed), `ERD_QA_MYSQL_HOST` with `ERD_QA_CA` / `ERD_QA_WRONG_HOST`, or `ERD_QA_SQLITE_FILE`. Credentials come from `ERD_QA_PASSWORD_FILE` or `ERD_QA_PASSWORD`. These fixtures must be isolated test databases with `parents`/`children` tables and a single FK; the checks create diagram projects. Oracle and SQL Server test fixtures use explicit local transport exceptions, while production connections default to verified TLS.

### Browser demo in Docker

To run the package inside a disposable Laravel host app, with the current checkout mounted as a local Composer path dependency:

```bash
docker compose -f demo/compose.yaml up --build
```

Open `http://localhost:8080/` or `http://localhost:8080/erd` (use `buntinho` instead of `localhost` when running on that host). In this demo container only, `/` redirects to `/erd`; installing ERD4Dev through Composer does not change the host application's root route. The container creates a Laravel application, uses SQLite for saved diagrams, and exposes the package's normal dashboard, Livewire update endpoint, schema editor and relational editor. Local-environment access is enabled by the package middleware. Generated Blueprint drafts are written to `demo/blueprints/` on the host; the SQLite database lives in `demo/storage/`. Both are ignored by Git. Stop the container with `Ctrl+C` and remove it with `docker compose -f demo/compose.yaml down`.

The `demo/` harness is excluded from Composer archives via `.gitattributes`; it does not add a web app or deployment step to the release workflow on `main`.

## Releases

Develop changes on `develop` and open a pull request into `main`. The **Test and release** workflow tests Laravel 12 and 13 on pull requests and pushes to either branch. Every push to `main`, including a merge from `develop`, publishes a stable Git tag and a GitHub release only after both test jobs pass. The first tag is `v0.1.0`. Subsequent releases inspect commit messages since the latest stable tag: `feat:` or `feat(scope):` increments minor, a conventional commit with `!:` or a `BREAKING CHANGE:` footer increments major, and other changes increment patch. The highest increment wins. Direct pushes to `main` also publish a release, so use pull requests for reviewed changes.

Use conventional commit messages on `develop`; with squash merges, include the desired prefix in the final squash commit message. **Actions → Test and release → Run workflow** on `main` can bootstrap or retry publication. Re-running a workflow for a commit that already has a release reuses its tag instead of creating another version. Existing tags are never moved. Versions come from Git tags; do not add a `version` field to `composer.json`.

Keep the Packagist GitHub webhook enabled. For an explicit update request on each release, add repository Actions secrets **PACKAGIST_USERNAME** and **PACKAGIST_TOKEN**, using a Packagist account with maintainer access. The token is available in the Packagist account profile. Without these secrets, the workflow relies on the existing webhook and emits a warning.

After publishing, a separate job polls the public Composer metadata for the exact tag, commit and WireFlow requirement. If the release is not visible after approximately 15 minutes plus network time, that job fails with an explanation. The GitHub release remains published. Check **View Log** on Packagist and re-run the workflow after fixing synchronization; re-running is safe. Creating a tag does not bypass Packagist propagation or the consuming application's alpha dependency restrictions.

## Support and contributions

Report bugs and request features through [GitHub Issues](https://github.com/makermindclub/erd4dev/issues). Include your PHP, Laravel and Livewire versions and steps to reproduce the problem. Pull requests are welcome; run the integration tests before submitting changes.

## License

ERD4Dev is distributed under the [MIT license](https://github.com/makermindclub/erd4dev/blob/main/LICENSE). Third-party license notices are available in [`licenses/`](https://github.com/makermindclub/erd4dev/tree/main/licenses).

### Guided relationships

Independent relational boards (SQL/JSON/database imports) offer a guided relationship editor. Choose two tables, answer how many records can relate in each direction, and choose whether the foreign key is optional. The editor shows the rule in plain language and the exact column, NULL and UNIQUE changes before saving. Existing primary/unique protection is never silently removed.

One-to-one and many-to-one rules can reuse existing columns or create columns with the referenced key’s type. Many-to-many rules create an intermediate table with two foreign keys and a composite primary key. The Blueprint preview runs the real draft generator on a temporary model; it does not save the diagram or write a draft file. Review its warnings, including Eloquent’s composite-key limitations.

Click a relationship label to inspect its rules. ER-linked boards expose the same explanations in read-only form; structural edits belong in the ER source, followed by regeneration. Diagram edits do not change the connected database.

Run the client-side planning tests with `node --test tests/js/*.test.mjs`, alongside `composer test`.

## Authors

ERD4Dev was developed by the following students of the Technical Program in Informatics at the Federal Institute of Education, Science and Technology of Rio Grande do Norte (IFRN), Mossoró Campus:

- Arthur Ambrósio Praxedes Vieira
- Cauã Vitor Cabreira da Silva
- Cleber Raniele Firmino da Silva Júnior

The project was developed under the coordination and supervision of Professor Giovane Montine Moreira Gurgel.


## Relational table views and intelligent Arrange

Relational diagrams open in **Compact View** by default. Use **Table View** to show keys or all columns, or expand a single table using its header control. Full View preserves the existing editors. View preferences are saved per diagram; SQL and structural JSON retain every column.

Arrange organizes the relational graph using local hubs, structural pivot hints, disconnected components and measured table sizes. Connections use obstacle-aware orthogonal routes with distributed border ports; select or focus an arrow to inspect its FK columns. Optional column labels, compatible relationship grouping and semantic zoom are available in Table View.

Use **Tables** to search, select and save named groups of tables for the canvas. Database import also lets you browse databases on an allowed connection and select an initial set of tables. Related tables outside the selection appear under each table’s **↗ related** connector: click a name or drag its connector into the canvas to reveal it without rearranging existing tables. The initial import reads and saves the full schema snapshot on the server; only selected table details and their internal relationships are sent to the canvas. SQL, JSON and Blueprint output retain the complete model, subject to the existing Laravel-table filters. Revealing a table uses the saved snapshot and does not reconnect to the source database.

Relationship details open after a short hover and stay stationary. Click a relationship to pin its details at the canvas corner; close the card or press Escape to dismiss it.

The relational editor uses arrows with textual cardinalities. The ER editor uses Crow’s Foot. See [implementation and local validation](docs/scalable-relational-visualization.md) for architecture, measurements and review boundaries.
