<?php

namespace Makermind\Erd4dev\Tests;

use ArtisanFlow\WireFlow\WireFlowServiceProvider;
use Blueprint\Blueprint;
use Blueprint\BlueprintServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use Makermind\Erd4dev\ErdServiceProvider;
use Makermind\Erd4dev\Livewire\ProjectDashboard;
use Makermind\Erd4dev\Livewire\RelationalBoard;
use Makermind\Erd4dev\Models\Diagram;
use Makermind\Erd4dev\Services\BlueprintDraftGenerator;
use Makermind\Erd4dev\Services\ErToRelationalTransformer;
use Makermind\Erd4dev\Services\RelationalColumnUpdater;
use Makermind\Erd4dev\Support\DatabaseDiagramImporter;
use Makermind\Erd4dev\Support\ErDiagramImporter;
use Makermind\Erd4dev\Support\SqlDiagramImporter;
use Orchestra\Testbench\TestCase;

class PackageIntegrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LivewireServiceProvider::class, WireFlowServiceProvider::class, BlueprintServiceProvider::class, ErdServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]);
        $app['config']->set('session.driver', 'array');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require __DIR__.'/../database/migrations/2026_01_01_000000_create_erd_diagrams_table.php')->up();
    }

    public function test_only_configured_connections_are_offered_and_can_be_restricted(): void
    {
        config(['database.connections' => ['testing' => config('database.connections.testing')]]);
        config(['database.connections.empty' => ['driver' => 'mysql', 'database' => ''],
            'database.connections.remote' => ['driver' => 'pgsql', 'database' => 'app', 'password' => 'private-canary']]);
        $this->assertSame(['testing' => 'sqlite'], (new DatabaseDiagramImporter)->connections());
        config(['erd.import_connections' => ['testing', 'empty', 'remote']]);
        $this->assertSame(['testing' => 'sqlite', 'remote' => 'pgsql'], (new DatabaseDiagramImporter)->connections());
        config(['erd.import_connections' => ['testing']]);
        $this->assertSame(['testing' => 'sqlite'], (new DatabaseDiagramImporter)->connections());
        $component = Livewire::test(ProjectDashboard::class)->call('toggleImport', 'database');
        $component->assertSet('importConnection', 'testing')->assertDontSee('private-canary');
        $component->set('importConnection', 'remote')->call('importDatabaseProject')
            ->assertSet('importError', 'Select a connection configured in Laravel.');
        $this->assertSame(0, Diagram::count());
    }

    public function test_standalone_import_is_opt_in_and_does_not_flash_secrets(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        $this->get('/erd/import/database')->assertNotFound();
        config(['erd.ad_hoc_import' => true]);
        $this->get('/erd/import/database')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/erd/import/database', ['password' => 'private-canary'])
            ->assertUnprocessable()->assertDontSee('private-canary');
        $this->assertEmpty(session()->getOldInput());
    }

    public function test_standalone_mode_does_not_offer_the_hosts_internal_database(): void
    {
        config(['erd.ad_hoc_import' => true]);
        Livewire::test(ProjectDashboard::class)->call('toggleImport', 'database')
            ->assertRedirect(route('erd.import.database'));
        Livewire::test(ProjectDashboard::class)->set('importConnection', 'testing')
            ->call('importDatabaseProject')->assertSet('importError', 'Use a one-time connection in standalone mode.');
    }

    public function test_one_time_connection_imports_metadata_without_retaining_credentials(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $database = DB::connection('testing');
        Schema::create('customers', fn ($table) => $table->id());
        $manager = DB::partialMock();
        $manager->shouldReceive('connectUsing')->once()->withArgs(function ($name, $settings) {
            $this->assertSame('private-canary', $settings['password']);
            $this->assertSame('verify-full', $settings['sslmode']);
            $this->assertSame('/etc/ssl/certs/ca-certificates.crt', $settings['sslrootcert']);
            return str_starts_with($name, 'erd_import_');
        })->andReturn($database);
        $this->postJson('/erd/import/database', [
            'action' => 'import', 'driver' => 'pgsql', 'host' => 'db.example.com',
            'username' => 'reader', 'password' => 'private-canary', 'database' => 'app',
            'tls' => 'verify', 'name' => 'Imported database',
        ])->assertOk()->assertJsonStructure(['redirect'])->assertDontSee('private-canary')
            ->assertHeader('Cache-Control', 'no-store, private');
        $diagram = Diagram::firstOrFail();
        $this->assertContains('customers', array_column($diagram->data['tables'], 'name'));
        $this->assertStringNotContainsString('private-canary', $diagram->toJson());
        $this->assertEmpty(session()->getOldInput());
    }

    public function test_tls_material_is_private_and_deleted_even_after_connection_failure(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'db.example.com'], $key);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $pem);
        $path = null;
        $manager = DB::partialMock();
        $manager->shouldReceive('connectUsing')->once()->withArgs(function ($name, $settings) use (&$path) {
            $path = $settings['sslrootcert'];
            $this->assertSame(0600, fileperms($path) & 0777);
            return true;
        })->andThrow(new \RuntimeException('private-canary'));
        $this->post('/erd/import/database', [
            'action' => 'test', 'driver' => 'pgsql', 'host' => 'db.example.com',
            'username' => 'reader', 'password' => 'private-canary', 'tls' => 'custom',
            'ca' => \Illuminate\Http\UploadedFile::fake()->createWithContent('ca.pem', $pem),
        ])->assertUnprocessable()->assertDontSee('private-canary');
        $this->assertNotNull($path);
        $this->assertFileDoesNotExist($path);
        $this->assertEmpty(array_filter(array_keys(DB::getConnections()), fn ($name) => str_starts_with($name, 'erd_import_')));
        $this->assertSame(0, Diagram::count());
    }

    public function test_one_time_connection_rejects_dsn_injection_and_missing_tls_material(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $input = ['action' => 'test', 'driver' => 'pgsql', 'host' => 'db.example.com', 'username' => 'reader', 'tls' => 'verify'];
        foreach ([['host' => 'db;sslmode=disable'], ['database' => "app';sslmode=disable"], ['port' => 65536], ['tls' => 'mutual']] as $invalid) {
            $this->postJson('/erd/import/database', array_replace($input, $invalid))->assertUnprocessable();
        }
        $this->assertSame(0, Diagram::count());
    }

    public function test_mysql_snapshot_is_scoped_and_omits_only_unrepresentable_foreign_keys(): void
    {
        $definitions = [
            'integracoes_ifood' => ['columns' => ['id', 'empresa_id'], 'indexes' => [['name' => 'empresa_idx', 'columns' => ['empresa_id'], 'primary' => false, 'unique' => false]]],
            'ifood_merchant' => ['columns' => ['id', 'empresa_id'], 'foreign' => [['columns' => ['empresa_id'], 'foreign_table' => 'integracoes_ifood', 'foreign_columns' => ['empresa_id']]]],
            'entregadors_conquistas' => ['columns' => ['id', 'conquista_id'], 'foreign' => [['columns' => ['conquista_id'], 'foreign_table' => 'conquistas', 'foreign_columns' => ['id']]]],
            'entregadors_stickers' => ['columns' => ['id', 'sticker_id'], 'foreign' => [['columns' => ['sticker_id'], 'foreign_table' => 'stickers', 'foreign_columns' => ['id']]]],
            'parents' => ['columns' => ['id']],
            'children' => ['columns' => ['id', 'parent_id'], 'foreign' => [['columns' => ['parent_id'], 'foreign_table' => 'parents', 'foreign_columns' => ['id']]]],
        ];
        for ($i = 1; $i <= 185; $i++) {
            $definitions['table_'.$i] = ['columns' => ['id', 'parent_id']];
            if ($i <= 75) {
                $definitions['table_'.$i]['foreign'] = [['columns' => ['parent_id'], 'foreign_table' => 'parents', 'foreign_columns' => ['id']]];
            }
        }
        $data = (new DatabaseDiagramImporter)->importConnection($this->mysqlMetadataConnection($definitions), 'bee_entregame');
        $this->assertCount(191, $data['tables']);
        $this->assertCount(76, $data['foreignKeys']);
        $omitted = array_values(array_filter($data['warnings'], fn ($warning) => str_starts_with($warning, 'Omitted foreign key ')));
        $this->assertCount(3, $omitted);
        $notes = implode("\n", $omitted);
        $this->assertStringContainsString('entregadors_conquistas(conquista_id)', $notes);
        $this->assertStringContainsString('entregadors_stickers(sticker_id)', $notes);
        $this->assertStringContainsString('ifood_merchant(empresa_id)', $notes);
        $this->assertStringContainsString('complete PRIMARY or UNIQUE key', $notes);
        $merchant = collect($data['tables'])->firstWhere('name', 'ifood_merchant');
        $this->assertNull(collect($merchant['columns'])->firstWhere('name', 'empresa_id')['references']);
        $this->assertSame([], collect($data['tables'])->firstWhere('name', 'integracoes_ifood')['uniqueKeys']);
        $diagram = Diagram::create(['name' => 'Metadata regression', 'type' => Diagram::TYPE_RELATIONAL, 'data' => $data]);
        $this->assertSame($data, $diagram->fresh()->data);
        Gate::define('erd.access', fn ($user = null) => true);
        $this->get(route('erd.boards.relational', $diagram))->assertOk()->assertSee('Import notes')
            ->assertSee('entregadors_conquistas(conquista_id)')->assertSee('ifood_merchant(empresa_id)');
    }

    public function test_mysql_foreign_key_never_falls_back_to_same_named_table_in_another_database(): void
    {
        $database = $this->mysqlMetadataConnection([
            'parents' => ['columns' => ['id']],
            'children' => ['columns' => ['id', 'parent_id'], 'foreign' => [['columns' => ['parent_id'], 'foreign_schema' => 'beetesting', 'foreign_table' => 'parents', 'foreign_columns' => ['id']]]],
        ]);
        $data = (new DatabaseDiagramImporter)->importConnection($database, 'bee_entregame');
        $this->assertCount(2, $data['tables']);
        $this->assertSame([], $data['foreignKeys']);
        $this->assertStringContainsString('beetesting.parents', implode("\n", $data['warnings']));
    }

    public function test_mysql_snapshot_requires_a_complete_unique_target_and_preserves_valid_composite_keys(): void
    {
        $database = $this->mysqlMetadataConnection([
            'parents' => ['columns' => ['id', 'tenant_id', 'code'], 'indexes' => [['name' => 'tenant_code', 'columns' => ['tenant_id', 'code'], 'primary' => false, 'unique' => true]]],
            'complete' => ['columns' => ['id', 'tenant_id', 'code'], 'foreign' => [['columns' => ['tenant_id', 'code'], 'foreign_table' => 'parents', 'foreign_columns' => ['tenant_id', 'code']]]],
            'partial' => ['columns' => ['id', 'tenant_id'], 'foreign' => [['columns' => ['tenant_id'], 'foreign_table' => 'parents', 'foreign_columns' => ['tenant_id']]]],
            'missing_column' => ['columns' => ['id', 'parent_id'], 'foreign' => [['columns' => ['parent_id'], 'foreign_table' => 'parents', 'foreign_columns' => ['absent']]]],
        ]);
        $data = (new DatabaseDiagramImporter)->importConnection($database, 'bee_entregame');
        $this->assertCount(2, $data['foreignKeys']);
        $this->assertSame(['tenant_id', 'code'], array_column($data['foreignKeys'], 'toColumn'));
        $this->assertCount(2, array_filter($data['warnings'], fn ($warning) => str_starts_with($warning, 'Omitted foreign key ')));
    }

    public function test_one_time_import_reports_schema_limits_separately_from_connection_errors(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $definitions = [];
        for ($i = 0; $i <= 250; $i++) {
            $definitions['table_'.$i] = ['columns' => ['id']];
        }
        $connection = $this->mysqlMetadataConnection($definitions);
        DB::partialMock()->shouldReceive('connectUsing')->once()->andReturn($connection);
        $this->postJson('/erd/import/database', [
            'action' => 'import', 'driver' => 'mysql', 'host' => 'db.example.com', 'username' => 'reader',
            'password' => 'private-canary', 'database' => 'bee_entregame', 'tls' => 'disabled', 'name' => 'Too large',
        ])->assertUnprocessable()->assertJsonPath('error', 'Schema import failed: Limit: 250 tables per import.')
            ->assertDontSee('private-canary');
        $this->assertSame(0, Diagram::count());
    }

    public function test_metadata_read_errors_do_not_expose_driver_messages_or_credentials(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $connection = $this->mysqlMetadataConnection([], new \RuntimeException('DSN contains private-canary'));
        DB::partialMock()->shouldReceive('connectUsing')->once()->andReturn($connection);
        $this->postJson('/erd/import/database', [
            'action' => 'import', 'driver' => 'mysql', 'host' => 'db.example.com', 'username' => 'reader',
            'password' => 'private-canary', 'database' => 'bee_entregame', 'tls' => 'disabled', 'name' => 'Unavailable metadata',
        ])->assertUnprocessable()
            ->assertJsonPath('error', 'The connection succeeded, but schema metadata could not be read. Check metadata read permissions and supported database features.')
            ->assertDontSee('private-canary');
        $this->assertSame(0, Diagram::count());
    }

    public function test_project_storage_errors_do_not_report_a_successful_connection_as_failed(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $connection = $this->mysqlMetadataConnection(['parents' => ['columns' => ['id']]]);
        Schema::drop(config('erd.table'));
        DB::partialMock()->shouldReceive('connectUsing')->once()->andReturn($connection);
        $this->postJson('/erd/import/database', [
            'action' => 'import', 'driver' => 'mysql', 'host' => 'db.example.com', 'username' => 'reader',
            'password' => 'private-canary', 'database' => 'bee_entregame', 'tls' => 'disabled', 'name' => 'Unavailable storage',
        ])->assertUnprocessable()
            ->assertJsonPath('error', 'The schema was read, but the project could not be saved. Check diagram storage availability.')
            ->assertDontSee('private-canary');
    }

    public function test_sql_file_import_still_rejects_non_unique_reference_targets(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A foreign key must reference a complete PRIMARY or UNIQUE key.');
        (new SqlDiagramImporter)->parse('CREATE TABLE parents (id INT PRIMARY KEY, code INT); CREATE TABLE children (id INT PRIMARY KEY, code INT REFERENCES parents(code));', 'mysql');
    }

    private function mysqlMetadataConnection(array $definitions, ?\Throwable $failure = null): \Illuminate\Database\Connection
    {
        $schema = $this->createMock(\Illuminate\Database\Schema\MySqlBuilder::class);
        $tables = array_map(fn ($name) => ['name' => $name, 'schema' => 'bee_entregame', 'schema_qualified_name' => 'bee_entregame.'.$name], array_keys($definitions));
        $listing = $schema->expects($this->once())->method('getTables')->with('bee_entregame');
        if ($failure !== null) {
            $listing->willThrowException($failure);
        } else {
            $listing->willReturn($tables);
        }
        $definition = fn ($qualified) => $definitions[substr($qualified, strlen('bee_entregame.'))];
        $schema->method('getColumns')->willReturnCallback(fn ($table) => array_map(fn ($name) => ['name' => $name, 'type' => 'bigint', 'nullable' => false], $definition($table)['columns']));
        $schema->method('getIndexes')->willReturnCallback(fn ($table) => [
            ['name' => 'PRIMARY', 'columns' => ['id'], 'primary' => true, 'unique' => true], ...($definition($table)['indexes'] ?? []),
        ]);
        $schema->method('getForeignKeys')->willReturnCallback(fn ($table) => $definition($table)['foreign'] ?? []);
        $connection = $this->createMock(\Illuminate\Database\Connection::class);
        $connection->method('getDriverName')->willReturn('mysql');
        $connection->method('getDatabaseName')->willReturn('bee_entregame');
        $connection->method('getSchemaBuilder')->willReturn($schema);
        $connection->method('getPdo')->willReturn(DB::connection('testing')->getPdo());

        return $connection;
    }

    public function test_standalone_sql_server_uses_encryption_and_its_native_port(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $connection = DB::connection('testing');
        DB::partialMock()->shouldReceive('connectUsing')->once()->withArgs(function ($name, $settings) {
            $this->assertSame('sqlsrv', $settings['driver']);
            $this->assertSame(1433, $settings['port']);
            $this->assertSame('master', $settings['database']);
            $this->assertSame('yes', $settings['encrypt']);
            $this->assertSame('false', $settings['trust_server_certificate']);
            return true;
        })->andReturn($connection);
        $this->postJson('/erd/import/database', ['action' => 'test', 'driver' => 'sqlsrv', 'host' => 'sql.example.com', 'username' => 'reader', 'tls' => 'verify'])
            ->assertOk()->assertJsonPath('message', 'Connection successful.');
    }

    public function test_standalone_mariadb_is_an_explicit_driver(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $connection = DB::connection('testing');
        DB::partialMock()->shouldReceive('connectUsing')->once()->withArgs(fn ($name, $settings) => $settings['driver'] === 'mariadb' && $settings['port'] === 3306)->andReturn($connection);
        $this->postJson('/erd/import/database', ['action' => 'test', 'driver' => 'mariadb', 'host' => 'db.example.com', 'username' => 'reader', 'tls' => 'disabled'])
            ->assertOk();
    }

    public function test_aurora_and_iam_connections_cannot_disable_certificate_verification(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        foreach ([['driver' => 'aurora-mysql'], ['driver' => 'mysql', 'auth_mode' => 'iam']] as $profile) {
            foreach (['disabled', 'require'] as $tls) {
                $this->postJson('/erd/import/database', $profile + ['action' => 'test', 'host' => 'cluster.example.com', 'username' => 'reader', 'tls' => $tls])
                    ->assertUnprocessable()->assertJsonPath('error', 'Aurora and IAM connections require verified TLS.');
            }
        }
    }

    public function test_aurora_uses_the_mysql_driver_without_truncating_iam_tokens(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $connection = $this->createMock(\Illuminate\Database\Connection::class);
        $connection->method('getPdo')->willReturn(DB::connection('testing')->getPdo());
        $connection->method('selectOne')->willReturn((object) ['Value' => 'TLS_AES_256_GCM_SHA384']);
        $token = str_repeat('signed-token-canary', 300);
        DB::partialMock()->shouldReceive('connectUsing')->once()->withArgs(function ($name, $settings) use ($token) {
            $this->assertSame('mysql', $settings['driver']);
            $this->assertSame($token, $settings['password']);
            $this->assertSame(3306, $settings['port']);
            return true;
        })->andReturn($connection);
        $this->postJson('/erd/import/database', ['action' => 'test', 'driver' => 'aurora-mysql', 'host' => 'cluster.example.com', 'username' => 'reader', 'password' => $token, 'auth_mode' => 'iam', 'tls' => 'verify'])
            ->assertOk()->assertDontSee('signed-token-canary');
    }

    public function test_sqlite_upload_imports_metadata_and_deletes_its_temporary_copy(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $path = tempnam(sys_get_temp_dir(), 'erd-test-sqlite-');
        try {
            $db = new \PDO('sqlite:'.$path);
            $db->exec("CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT); INSERT INTO customers VALUES (1, 'private-row-canary')");
            $db = null;
            $before = hash_file('sha256', $path);
            $this->post('/erd/import/database', [
                'action' => 'import', 'driver' => 'sqlite', 'name' => 'Uploaded SQLite',
                'sqlite_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('database.sqlite', file_get_contents($path)),
            ])->assertOk()->assertJsonStructure(['redirect']);
            $diagram = Diagram::firstOrFail();
            $this->assertSame(['customers'], array_column($diagram->data['tables'], 'name'));
            $this->assertSame('sqlite', $diagram->data['dialect']);
            $this->assertStringNotContainsString('private-row-canary', $diagram->toJson());
            $this->assertStringNotContainsString(sys_get_temp_dir(), $diagram->toJson());
            $this->assertSame($before, hash_file('sha256', $path));
            $this->assertSame([], glob(sys_get_temp_dir().'/erd-sqlite-*'));
        } finally {
            unlink($path);
        }
    }

    public static function oracleSchemaContexts(): array
    {
        return ['own schema' => [true], 'other accessible schema' => [false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('oracleSchemaContexts')]
    public function test_oracle_snapshot_reads_bound_dictionary_metadata_and_preserves_numeric_sizes(bool $ownSchema): void
    {
        $connection = $this->createMock(\Illuminate\Database\Connection::class);
        $connection->method('getDriverName')->willReturn('oracle');
        $connection->expects($this->never())->method('getSchemaBuilder');
        $connection->method('selectOne')->willReturn((object) ['owner' => 'APP', 'login' => $ownSchema ? 'APP' : 'LOGIN']);
        $connection->method('select')->willReturnCallback(function ($sql, $bindings = []) {
            $sql = str_replace('user_', 'all_', $sql);
            $this->assertSame('APP', $bindings[0]);
            if (str_contains($sql, 'from all_tables')) {
                return [(object) ['name' => 'PARENTS', 'schema' => 'APP'], (object) ['name' => 'CHILDREN', 'schema' => 'APP']];
            }
            $table = $bindings[1];
            if (str_contains($sql, 'from all_tab_columns')) {
                $column = fn ($name, $type, $precision = null, $scale = null, $length = 0) => (object) [
                    'name' => $name, 'type' => $type, 'precision' => $precision, 'scale' => $scale,
                    'char_length' => $length, 'data_length' => $length, 'nullable' => 'N', 'identity_column' => 'NO',
                ];
                return $table === 'PARENTS'
                    ? [$column('ID', 'NUMBER', 10, 0), $column('NAME', 'VARCHAR2', null, null, 80), $column('AMOUNT', 'NUMBER', 12, 2), $column('UNBOUNDED', 'NUMBER'), $column('ROUNDED', 'NUMBER', 12, -2)]
                    : [$column('ID', 'NUMBER', 10, 0), $column('PARENT_ID', 'NUMBER', 10, 0)];
            }
            if (str_contains($sql, 'r_constraint_name')) {
                return $table === 'CHILDREN' ? [(object) ['name' => 'FK_PARENT', 'column_name' => 'PARENT_ID', 'foreign_schema' => 'APP', 'foreign_table' => 'PARENTS', 'foreign_column' => 'ID']] : [];
            }
            if (str_contains($sql, 'from all_indexes')) return [];
            if (str_contains($sql, 'from all_constraints')) {
                return [(object) ['name' => 'PK_'.$table, 'column_name' => 'ID', 'kind' => 'P']];
            }
            throw new \RuntimeException('Unexpected metadata query');
        });
        $data = (new DatabaseDiagramImporter)->importConnection($connection, 'FREEPDB1');
        $this->assertCount(2, $data['tables']);
        $this->assertCount(1, $data['foreignKeys']);
        $parent = collect($data['tables'])->firstWhere('name', 'PARENTS');
        $this->assertSame(80, collect($parent['columns'])->firstWhere('name', 'NAME')['length']);
        $amount = collect($parent['columns'])->firstWhere('name', 'AMOUNT');
        $this->assertSame(12, $amount['precision']);
        $this->assertSame(2, $amount['scale']);
        $this->assertSame('NUMBER', collect($parent['columns'])->firstWhere('name', 'UNBOUNDED')['customType']);
        $this->assertSame('NUMBER(12,-2)', collect($parent['columns'])->firstWhere('name', 'ROUNDED')['customType']);
    }

    public function test_oracle_form_uses_service_name_and_does_not_accept_tns_injection(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $connection = DB::connection('testing');
        DB::partialMock()->shouldReceive('connectUsing')->twice()->withArgs(function ($name, $settings) {
            $this->assertSame('oracle', $settings['driver']);
            $this->assertSame('AL32UTF8', $settings['charset']);
            $this->assertStringContainsString('(SERVICE_NAME=FREEPDB1)', $settings['tns']);
            $this->assertStringContainsString('(PORT=1521)', $settings['tns']);
            if (str_contains($settings['tns'], '(PROTOCOL=TCPS)')) {
                $this->assertStringContainsString('(SSL_SERVER_DN_MATCH=YES)', $settings['tns']);
                $this->assertStringContainsString('(WALLET_LOCATION=SYSTEM)', $settings['tns']);
            }
            return true;
        })->andReturn($connection);
        $input = ['action' => 'test', 'driver' => 'oracle', 'host' => 'oracle.example.com', 'username' => 'reader', 'database' => 'FREEPDB1', 'tls' => 'disabled'];
        $this->postJson('/erd/import/database', $input)->assertOk();
        $input['tls'] = 'verify';
        $this->postJson('/erd/import/database', $input)->assertOk();
        $input['database'] = 'FREEPDB1)(ADDRESS=(HOST=other))';
        $this->postJson('/erd/import/database', $input)->assertUnprocessable();
    }

    public function test_oracle_host_connections_accept_service_or_tns_without_publishing_credentials(): void
    {
        config(['database.connections.oracle' => ['driver' => 'oracle', 'service_name' => 'FREEPDB1', 'password' => 'private-oracle-canary'], 'erd.import_connections' => ['oracle']]);
        $this->assertSame(['oracle' => 'oracle'], (new DatabaseDiagramImporter)->connections());
        Livewire::test(ProjectDashboard::class)->call('toggleImport', 'database')->assertSet('importConnection', 'oracle')
            ->assertDontSee('private-oracle-canary')->assertDontSee('FREEPDB1');
        config(['database.connections.oracle' => ['driver' => 'oracle', 'tns' => 'private-tns-canary']]);
        $this->assertSame(['oracle' => 'oracle'], (new DatabaseDiagramImporter)->connections());
    }

    public function test_sqlite_upload_does_not_accept_server_paths_or_non_sqlite_content(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        $input = ['action' => 'import', 'driver' => 'sqlite', 'name' => 'Invalid upload', 'database' => '/var/lib/erd4dev/database.sqlite'];
        $this->postJson('/erd/import/database', $input)->assertUnprocessable();
        $this->post('/erd/import/database', $input + ['sqlite_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('fake.sqlite', 'not a database')])
            ->assertUnprocessable()->assertJsonPath('error', 'Upload a valid SQLite database file.');
        $this->assertSame(0, Diagram::count());
    }

    public function test_access_is_denied_until_host_grants_permission(): void
    {
        $this->get('/erd')->assertForbidden();
        $this->get('/erd/schema')->assertForbidden();
    }

    public function test_blueprint_parses_imported_keys_and_column_attributes(): void
    {
        $data = (new SqlDiagramImporter)->parse(<<<'SQL'
            CREATE TABLE order_lines (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                order_number VARCHAR(20) NOT NULL REFERENCES orders (number),
                state ENUM('', '0', 'in review'),
                signature BINARY(16)
            );
            CREATE TABLE orders (number VARCHAR(20) PRIMARY KEY, UNIQUE (number));
            SQL, 'mysql')['relational'];

        $draft = (new BlueprintDraftGenerator)->generate($data);
        $blueprint = $this->app->make(Blueprint::class);
        $models = $blueprint->analyze($blueprint->parse($draft['yaml'], false))->models();

        $this->assertSame(['Order', 'OrderLine'], array_keys($models));
        $columns = $models['OrderLine']->columns();
        $this->assertContains('unsigned', $columns['id']->modifiers());
        $this->assertContains('autoIncrement', $columns['id']->modifiers());
        $this->assertSame('orders.number', $columns['order_number']->isForeignKey());
        $this->assertSame(['', '0', 'in review'], $columns['state']->attributes());
        $this->assertSame(['16', 'true'], $columns['signature']->attributes());
    }

    public function test_er_example_draft_preserves_column_sizes_after_board_normalization(): void
    {
        $example = file_get_contents(__DIR__.'/../resources/examples/marketplace-er.json');
        $diagram = ErDiagramImporter::parse($example);
        $address = array_search('addresses', array_column($diagram['entities'], 'id'), true);
        $diagram['entities'][$address]['name'] = 'Delivery Address';
        $data = (new ErToRelationalTransformer)->transform($diagram);
        $data['tables'] = (new RelationalColumnUpdater)->dialect($data['tables'], $data['dialect']);
        $draft = (new BlueprintDraftGenerator)->generate($data, fromEr: true);

        $this->assertStringContainsString('table: delivery_address', $draft['yaml']);
        $this->assertStringContainsString('decimal:10,2', $draft['yaml']);
        $this->assertStringContainsString('ER table Delivery Address is named delivery_address', $draft['yaml']);
        $this->assertContains('Delivery Address', array_column($data['tables'], 'name'));
    }

    public function test_sqlite_snapshot_does_not_turn_a_partial_index_into_an_unconditional_unique_key(): void
    {
        DB::statement('CREATE TABLE contacts (id INTEGER PRIMARY KEY, email TEXT, deleted_at TEXT)');
        DB::statement('CREATE UNIQUE INDEX contacts_email_active ON contacts (email) WHERE deleted_at IS NULL');

        $data = (new DatabaseDiagramImporter)->import('testing');
        $contacts = collect($data['tables'])->firstWhere('name', 'contacts');

        $this->assertSame([], $contacts['uniqueKeys']);
        $this->assertContains('Partial UNIQUE index contacts_email_active on contacts was omitted.', $data['warnings']);
    }

    public function test_panel_uses_package_views_and_precompiled_assets(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);

        $this->get('/erd')->assertOk()
            ->assertSee('/erd/assets/erd.css', false)
            ->assertSee('/erd/assets/erd.js', false)
            ->assertSee('/erd/assets/erd.js?v='.substr(hash_file('sha256', __DIR__.'/../dist/erd.js'), 0, 12), false)
            ->assertSee('/erd/assets/erd.css?v='.substr(hash_file('sha256', __DIR__.'/../dist/erd.css'), 0, 12), false)
            ->assertDontSee('@vite', false)
            ->assertDontSee('Create conversion example project')
            ->assertDontSee('Conversion matrix');
        $this->get('/erd/assets/examples/er-conversion-cases.json')->assertNotFound();
        $this->get('/erd/assets/examples/marketplace-er.json')->assertOk();
        $this->get('/erd/assets/examples/clinic-er.json')->assertOk();
        $this->get('/erd/schema')->assertOk()->assertSee('flow-container');
        $this->assertTrue(config('livewire.inject_assets'));
        $this->assertTrue(Schema::hasTable('erd_diagrams'));
        $this->assertFalse(Schema::hasTable('diagrams'));
    }

    public function test_create_and_open_diagram_without_demo_application(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);

        Livewire::test(ProjectDashboard::class)
            ->set('projectName', 'Package project')
            ->call('createProject')
            ->assertHasNoErrors();

        $diagram = Diagram::sole();
        $this->assertSame('Package project', $diagram->name);
        $this->get(route('erd.boards.er', $diagram))->assertOk();
    }

    public function test_relational_link_and_cascade_use_package_table(): void
    {
        $source = Diagram::create(['name' => 'ER', 'type' => 1, 'data' => []]);
        $relational = Diagram::create([
            'name' => 'Relational', 'type' => 2, 'data' => [], 'source_diagram_id' => $source->id,
        ]);
        $this->assertTrue($source->relationalDiagram->is($relational));
        $source->delete();
        $this->assertSame(0, Diagram::count());
    }

    public function test_json_import_preserves_relational_models_and_supports_export_round_trips(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        $json = file_get_contents(__DIR__.'/Fixtures/relational-model.json');
        $data = json_decode($json, true);
        unset($data['_comment']);

        Livewire::test(ProjectDashboard::class)
            ->set('importJson', '{invalid')
            ->call('importProject')
            ->set('importJson', $json)
            ->call('importProject')
            ->call('importProject')
            ->assertSet('importError', '')
            ->assertRedirect(route('erd.boards.relational', Diagram::sole()));

        $diagram = Diagram::sole();
        $this->assertSame(Diagram::TYPE_RELATIONAL, $diagram->type);
        $this->assertNull($diagram->source_diagram_id);
        $this->assertSame($data, $diagram->data);

        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram])
            ->assertSet('tables', $data['tables'])
            ->assertSet('foreignKeys', $data['foreignKeys'])
            ->call('openSqlPreview')
            ->assertSet('sqlError', null);

        Livewire::test(ProjectDashboard::class)
            ->set('importJson', $board->instance()->getJsonPreviewProperty())
            ->call('importProject')
            ->call('importProject')
            ->assertRedirect();
        $this->assertSame($data, Diagram::latest('id')->first()->data);
    }

    public function test_file_imports_require_table_selection_and_preserve_the_complete_model(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        foreach (['sql', 'json'] as $format) {
            $raw = $format === 'sql' ? file_get_contents(__DIR__.'/Fixtures/scalable-visualization.sql') : file_get_contents(__DIR__.'/Fixtures/relational-model.json');
            $action = $format === 'sql' ? 'importSqlProject' : 'importProject';
            $component = Livewire::test(ProjectDashboard::class)->call('toggleImport', $format)
                ->set($format === 'sql' ? 'importSql' : 'importJson', $raw);
            if ($format === 'sql') $component->set('importDialect', 'sqlite');
            $before = Diagram::count();
            $component->call($action)->assertNoRedirect()->assertSet('fileSelectionReady', true);
            $this->assertSame($before, Diagram::count());
            $catalog = $component->get('fileTableCatalog');
            $component->set('importTables', [])->call($action)->assertNoRedirect();
            $component->set('importTables', ['unknown'])->call($action)->assertNoRedirect();
            $component->set('importTables', [$catalog[0]['id']])->set('importGroupName', 'Focus')->call($action)->assertRedirect();
            $diagram = Diagram::latest('id')->first();
            $this->assertCount(count($catalog), $diagram->data['tables']);
            $this->assertSame([$catalog[0]['id']], $diagram->data['visualization']['canvas']['tableIds']);
            Livewire::test(RelationalBoard::class, ['diagram' => $diagram])->assertCount('tables', 1);
        }
    }

    public function test_changed_file_requires_a_fresh_selection(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        Livewire::test(ProjectDashboard::class)->call('toggleImport', 'sql')->set('importDialect', 'sqlite')
            ->set('importSql', 'CREATE TABLE users (id INTEGER PRIMARY KEY);')->call('importSqlProject')
            ->set('importSql', 'CREATE TABLE companies (id INTEGER PRIMARY KEY);')->call('importSqlProject')
            ->assertNoRedirect()->assertSet('fileTableCatalog.0.name', 'companies');
        $this->assertSame(0, Diagram::count());
    }

    public function test_invalid_relational_json_does_not_create_diagrams(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        $data = json_decode(file_get_contents(__DIR__.'/Fixtures/relational-model.json'), true);
        $data['foreignKeys'][0]['toTable'] = 'missing';
        Livewire::test(ProjectDashboard::class)
            ->set('importJson', json_encode($data))
            ->call('importProject')
            ->assertSet('importError', 'A foreign key references a missing table or column.');
        $this->assertSame(0, Diagram::count());

        $data['tables'][0]['columns'] = 'invalid';
        Livewire::test(ProjectDashboard::class)
            ->set('importJson', json_encode($data))
            ->call('importProject')
            ->assertNoRedirect();
        $this->assertSame(0, Diagram::count());
    }

    public function test_json_import_still_accepts_er_diagrams(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        $json = file_get_contents(__DIR__.'/../resources/examples/marketplace-er.json');

        Livewire::test(ProjectDashboard::class)
            ->set('importProjectName', 'Imported ER')
            ->set('importJson', $json)
            ->call('importProject')
            ->assertRedirect(route('erd.boards.er', Diagram::sole()));

        $this->assertSame(Diagram::TYPE_ENTITY_RELATIONSHIP, Diagram::sole()->type);
        $this->assertCount(6, Diagram::sole()->data['relations']);
    }

    public function test_livewire_updates_recheck_access_after_permission_is_revoked(): void
    {
        $allowed = true;
        Gate::define('erd.access', function ($user = null) use (&$allowed): bool {
            return $allowed;
        });
        $response = $this->get('/erd')->assertOk();
        preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $matches);
        $this->assertNotEmpty($matches);
        $allowed = false;

        $this->postJson('/erd/update', [
            '_token' => csrf_token(),
            'components' => [[
                'snapshot' => html_entity_decode($matches[1], ENT_QUOTES),
                'updates' => ['projectName' => 'Forbidden project'],
                'calls' => [['method' => 'createProject', 'params' => [], 'path' => '']],
            ]],
        ], ['X-Livewire' => 'true'])->assertForbidden();
        $this->assertSame(0, Diagram::count());
    }

    public function test_local_environment_can_create_a_project_without_login(): void
    {
        $this->app['env'] = 'local';
        Schema::dropIfExists('erd_diagrams');
        $response = $this->get('/erd')->assertOk();
        preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $matches);
        $this->postJson('/erd/update', [
            '_token' => csrf_token(),
            'components' => [[
                'snapshot' => html_entity_decode($matches[1], ENT_QUOTES),
                'updates' => ['projectName' => 'Local project'],
                'calls' => [['method' => 'createProject', 'params' => [], 'path' => '']],
            ]],
        ], ['X-Livewire' => 'true'])->assertOk();
        $this->assertSame('Local project', Diagram::sole()->name);
        (require __DIR__.'/../database/migrations/2026_01_01_000000_create_erd_diagrams_table.php')->up();
        $this->get('/erd')->assertOk();
        $this->assertSame('Local project', Diagram::sole()->name);
    }

    public function test_assets_are_available_without_publishing_and_paths_are_restricted(): void
    {
        $this->app['env'] = 'local';
        foreach (['erd.js', 'erd.css', 'livewire.js', 'examples/clinic-er.json'] as $file) {
            $this->get('/erd/assets/'.$file)->assertOk();
        }
        $this->get('/erd/assets/composer.json')->assertNotFound();
        $this->get('/erd/assets/../composer.json')->assertNotFound();
    }

    public function test_host_routes_and_livewire_endpoint_are_preserved(): void
    {
        $this->app['env'] = 'local';
        Route::get('/', fn () => 'Host home');
        Route::get('/schema', fn () => 'Host schema');
        $uri = Livewire::getUpdateUri();
        $response = $this->get('/erd')->assertOk()->assertSee('/erd/update', false);
        preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $matches);
        $this->get('/')->assertSee('Host home');
        $this->get('/schema')->assertSee('Host schema');
        $this->assertSame($uri, Livewire::getUpdateUri());
        $this->postJson($uri, ['_token' => csrf_token(), 'components' => [[
            'snapshot' => html_entity_decode($matches[1], ENT_QUOTES), 'updates' => [], 'calls' => [],
        ]]], ['X-Livewire' => 'true'])->assertOk();
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->getName() ?? '', 'erd.')) {
                $this->assertStringStartsWith('erd', $route->uri());
            }
        }
    }

    public function test_installer_publishes_assets_and_an_idempotent_runnable_migration(): void
    {
        $migration = database_path('migrations/2026_01_01_000000_create_erd_diagrams_table.php');
        $this->assertFileDoesNotExist($migration);
        $assets = public_path('vendor/erd');
        $this->assertDirectoryDoesNotExist($assets);
        try {
            $this->artisan('erd:install')->assertSuccessful();
            $this->artisan('erd:install')->assertSuccessful();
            $this->assertFileExists($migration);
            $this->assertFileExists($assets.'/erd.js');
            $this->assertFileExists($assets.'/erd.css');
            $this->assertFileDoesNotExist($assets.'/examples/er-conversion-cases.json');
            $this->assertFileExists($assets.'/examples/marketplace-er.json');
            $this->assertFileExists($assets.'/examples/clinic-er.json');
            Schema::dropIfExists('erd_diagrams');
            $this->artisan('migrate', ['--path' => $migration, '--realpath' => true])
                ->assertSuccessful();
            $this->assertTrue(Schema::hasTable('erd_diagrams'));
        } finally {
            if (is_file($migration)) {
                unlink($migration);
            }
            (new Filesystem)->deleteDirectory($assets);
        }
    }

    public function test_package_views_can_be_cached(): void
    {
        $this->artisan('view:cache')->assertSuccessful();
        $this->artisan('view:clear')->assertSuccessful();
    }
    private function guidedRelationshipFixture(array $changes = []): array
    {
        $data = (new SqlDiagramImporter)->parse('CREATE TABLE customers (id INTEGER PRIMARY KEY, email VARCHAR(80)); CREATE TABLE orders (id INTEGER PRIMARY KEY, note VARCHAR(80));', 'sqlite')['relational'];
        $customer = collect($data['tables'])->firstWhere('name', 'customers');
        $order = collect($data['tables'])->firstWhere('name', 'orders');
        $plan = array_replace([
            'name' => 'orders_customer', 'fromTable' => $order['id'], 'toTable' => $customer['id'],
            'fromColumns' => [''], 'toColumns' => [$customer['columns'][0]['id']],
            'newColumnNames' => ['customer_id'], 'kind' => 'many-to-one', 'optional' => false,
            'junctionName' => '',
        ], $changes);
        $diagram = Diagram::create(['name' => 'Guided relationship', 'type' => Diagram::TYPE_RELATIONAL, 'data' => $data]);

        return [$diagram, $plan];
    }

    public function test_guided_relationship_creates_required_fk_and_blueprint_from_the_same_plan(): void
    {
        [$diagram, $plan] = $this->guidedRelationshipFixture();
        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram]);
        $before = $diagram->fresh()->data;
        $preview = $board->instance()->previewGuidedRelationship($plan);
        $this->assertTrue($preview['ok']);
        $this->assertStringContainsString('foreign:customers.id', $preview['yaml']);
        $this->assertSame($before, $diagram->fresh()->data, 'Preview must not save the proposed changes.');

        $board->call('createGuidedRelationship', $plan)->assertSet('foreignKeys.0.cardinality', 'N:1');
        $data = $diagram->fresh()->data;
        $order = collect($data['tables'])->firstWhere('name', 'orders');
        $column = collect($order['columns'])->firstWhere('name', 'customer_id');
        $this->assertFalse($column['nullable']);
        $this->assertStringContainsString('FK', $column['key']);
        $draft = (new BlueprintDraftGenerator)->generate($data);
        $this->assertSame($preview['yaml'], $draft['yaml']);
    }

    public function test_guided_one_to_one_sets_unique_and_optional_reference(): void
    {
        [$diagram, $plan] = $this->guidedRelationshipFixture(['kind' => 'one-to-one', 'optional' => true]);
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram])
            ->call('createGuidedRelationship', $plan)
            ->assertSet('foreignKeys.0.cardinality', '1:1')
            ->assertSet('foreignKeys.0.targetCard', 'cf-zero-one');
        $data = $diagram->fresh()->data;
        $table = collect($data['tables'])->firstWhere('name', 'orders');
        $this->assertContains(['customer_id'], $table['uniqueKeys']);
        $this->assertTrue(collect($table['columns'])->firstWhere('name', 'customer_id')['nullable']);
        $draft = (new BlueprintDraftGenerator)->generate($data);
        $this->assertStringContainsString('nullable', $draft['yaml']);
        $this->assertStringContainsString('unique: customer_id', $draft['yaml']);
    }

    public function test_guided_many_to_many_creates_a_junction_with_two_foreign_keys(): void
    {
        [$diagram, $plan] = $this->guidedRelationshipFixture();
        $order = collect($diagram->data['tables'])->firstWhere('name', 'orders');
        $plan = array_replace($plan, ['kind' => 'many-to-many', 'fromColumns' => [$order['columns'][0]['id']], 'junctionName' => 'customer_orders']);
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram])->call('createGuidedRelationship', $plan);
        $data = $diagram->fresh()->data;
        $junction = collect($data['tables'])->firstWhere('name', 'customer_orders');
        $this->assertNotNull($junction);
        $this->assertCount(2, $junction['columns']);
        $this->assertCount(2, $junction['primaryKey']);
        $this->assertCount(2, $data['foreignKeys']);
        foreach ($data['foreignKeys'] as $key) {
            $this->assertSame($junction['id'], $key['fromTable']);
            $this->assertSame('N:1', $key['cardinality']);
        }
        $draft = (new BlueprintDraftGenerator)->generate($data);
        $this->assertStringContainsString('foreign:customers.id', $draft['yaml']);
        $this->assertStringContainsString('foreign:orders.id', $draft['yaml']);
    }

    public function test_guided_invalid_plan_preserves_the_model_and_existing_primary_key(): void
    {
        [$diagram, $plan] = $this->guidedRelationshipFixture();
        $order = collect($diagram->data['tables'])->firstWhere('name', 'orders');
        $plan = array_replace($plan, ['fromColumns' => [$order['columns'][0]['id']], 'kind' => 'one-to-one', 'optional' => true]);
        $before = $diagram->data;
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram])
            ->call('createGuidedRelationship', $plan)->assertDispatched('relational-edit-rejected');
        $this->assertSame($before, $diagram->fresh()->data);
        $preview = Livewire::test(RelationalBoard::class, ['diagram' => $diagram])->instance()->previewGuidedRelationship($plan);
        $this->assertFalse($preview['ok']);
        $this->assertStringContainsString('primary', strtolower($preview['message']));
    }

    public function test_linked_board_can_explain_relationships_but_cannot_apply_guided_edits(): void
    {
        [$diagram, $plan] = $this->guidedRelationshipFixture();
        $source = Diagram::create(['name' => 'Source ER', 'type' => Diagram::TYPE_ENTITY_RELATIONSHIP, 'data' => []]);
        $diagram->update(['source_diagram_id' => $source->id]);
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram])
            ->call('openStructureEditor')->assertSet('showStructureEditor', true)
            ->call('createGuidedRelationship', $plan)->assertForbidden();
    }

    public function test_guided_composite_reference_preserves_pairing_and_unique_constraint(): void
    {
        $data = (new SqlDiagramImporter)->parse('CREATE TABLE accounts (tenant_id INTEGER NOT NULL, code VARCHAR(20) NOT NULL, PRIMARY KEY (tenant_id, code)); CREATE TABLE orders (id INTEGER PRIMARY KEY);', 'sqlite')['relational'];
        $target = collect($data['tables'])->firstWhere('name', 'accounts');
        $source = collect($data['tables'])->firstWhere('name', 'orders');
        $diagram = Diagram::create(['name' => 'Composite', 'type' => Diagram::TYPE_RELATIONAL, 'data' => $data]);
        $plan = ['name' => 'account_order', 'fromTable' => $source['id'], 'toTable' => $target['id'],
            'fromColumns' => ['', ''], 'toColumns' => array_column($target['columns'], 'id'),
            'newColumnNames' => ['account_tenant', 'account_code'], 'kind' => 'one-to-one', 'optional' => false, 'junctionName' => ''];
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram])->call('createGuidedRelationship', $plan);
        $saved = $diagram->fresh()->data;
        $this->assertCount(2, $saved['foreignKeys']);
        $this->assertSame(['tenant_id', 'code'], array_column($saved['foreignKeys'], 'toColumn'));
        $this->assertSame(['1:1', '1:1'], array_column($saved['foreignKeys'], 'cardinality'));
        $order = collect($saved['tables'])->firstWhere('name', 'orders');
        $this->assertContains(['account_tenant', 'account_code'], $order['uniqueKeys']);
        $column = collect($order['columns'])->firstWhere('name', 'account_code');
        $this->assertSame(20, $column['length']);
        $this->assertFalse($column['nullable']);
        $draft = (new BlueprintDraftGenerator)->generate($saved);
        $parsed = \Symfony\Component\Yaml\Yaml::parse($draft['yaml']);
        $this->assertContains(['unique' => 'account_tenant, account_code'], $parsed['models']['Order']['indexes']);
        $this->assertStringContainsString('Composite FK', implode(' ', $draft['warnings']));
    }

    public function test_guided_many_to_many_supports_self_references_without_column_collisions(): void
    {
        [$diagram, $plan] = $this->guidedRelationshipFixture();
        $source = collect($diagram->data['tables'])->firstWhere('name', 'customers');
        $key = [$source['columns'][0]['id']];
        $plan = array_replace($plan, ['fromTable' => $source['id'], 'fromColumns' => $key, 'toColumns' => $key,
            'kind' => 'many-to-many', 'junctionName' => 'customer_links']);
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram])->call('createGuidedRelationship', $plan);
        $junction = collect($diagram->fresh()->data['tables'])->firstWhere('name', 'customer_links');
        $this->assertSame(['left_customers_id', 'right_customers_id'], array_column($junction['columns'], 'name'));
        $this->assertSame(['left_customers_id', 'right_customers_id'], $junction['primaryKey']);
    }

    public function test_guided_many_side_does_not_silently_remove_existing_unique_keys(): void
    {
        [$diagram, $plan] = $this->guidedRelationshipFixture();
        $source = collect($diagram->data['tables'])->firstWhere('name', 'orders');
        $plan['fromColumns'] = [$source['columns'][0]['id']];
        $before = $diagram->data;
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram])
            ->call('createGuidedRelationship', $plan)->assertDispatched('relational-edit-rejected');
        $this->assertSame($before, $diagram->fresh()->data);
    }

    public function test_guided_invalid_or_incomplete_keys_do_not_create_columns_or_tables(): void
    {
        [$diagram, $plan] = $this->guidedRelationshipFixture();
        $target = collect($diagram->data['tables'])->firstWhere('name', 'customers');
        $before = $diagram->data;
        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram]);
        foreach ([['kind' => 'invalid'], ['toTable' => 'missing'], ['toColumns' => [$target['columns'][1]['id']]], ['newColumnNames' => ['id']]] as $change) {
            $board->call('createGuidedRelationship', array_replace($plan, $change))->assertDispatched('relational-edit-rejected');
            $this->assertSame($before, $diagram->fresh()->data);
        }
    }

    public function test_performance_seed_creates_repeatable_diagrams_without_domain_tables(): void
    {
        $this->artisan('erd:seed-performance', ['--tables' => '10,20,30', '--columns' => 8])->assertSuccessful();
        foreach ([10, 20, 30] as $count) {
            $diagram = Diagram::where('name', "Performance: {$count} tables")->firstOrFail();
            $this->assertCount($count, $diagram->data['tables']);
            $this->assertCount($count - 1, $diagram->data['foreignKeys']);
            $this->assertCount(8, $diagram->data['tables'][0]['columns']);
        }
        $this->artisan('erd:seed-performance', ['--tables' => '10,20,30', '--columns' => 8])->assertSuccessful();
        $this->assertSame(3, Diagram::count());
        $this->assertFalse(Schema::hasTable('customers_1'));
    }

    public function test_performance_seed_validates_all_sizes_before_writing(): void
    {
        foreach (['10,wrong', '0', '501', '1.5'] as $sizes) {
            $this->artisan('erd:seed-performance', ['--tables' => $sizes])->assertFailed();
        }
        $this->assertSame(0, Diagram::count());
    }

    public function test_dragging_one_table_only_acknowledges_its_position_without_rendering_the_board(): void
    {
        $this->artisan('erd:seed-performance', ['--tables' => '10'])->assertSuccessful();
        $diagram = Diagram::where('name', 'Performance: 10 tables')->firstOrFail();
        $before = $diagram->data;
        $id = $before['tables'][0]['id'];
        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram]);
        $expected = $before;
        $expected['tables'] = $board->get('tables');
        $board->call('onNodeDragEnd', $id, ['x' => 70.6, 'y' => 250.2]);
        $expected['tables'][0]['x'] = 71;
        $expected['tables'][0]['y'] = 250;
        // Existing persistence also records these derived metadata fields.
        $expected['customized'] = false;
        $this->assertEquals($expected, $diagram->fresh()->data);
        $board->assertDispatched('flow:updateNode', id: $id, changes: ['position' => ['x' => 71, 'y' => 250]])
            ->assertNotDispatched('flow:fromObject');
        $this->assertCount(1, $board->effects['dispatches']);
        $this->assertArrayNotHasKey('html', $board->effects);
    }

    public function test_drag_ignores_invalid_or_unknown_nodes_and_clamps_saved_coordinates(): void
    {
        [$diagram] = $this->guidedRelationshipFixture();
        $before = $diagram->data;
        $id = $before['tables'][0]['id'];
        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram]);
        foreach ([['missing', ['x' => 4, 'y' => 5]], [$id, ['x' => 'invalid', 'y' => 2]], [$id, ['x' => 2]]] as [$nodeId, $position]) {
            $board->call('onNodeDragEnd', $nodeId, $position)->assertNotDispatched('flow:updateNode')->assertNotDispatched('flow:fromObject');
            $this->assertEquals($before, $diagram->fresh()->data);
        }
        $board->call('onNodeDragEnd', $id, ['x' => 10001, 'y' => -10001])
            ->assertDispatched('flow:updateNode', id: $id, changes: ['position' => ['x' => 10000, 'y' => -10000]]);
        $this->assertSame(10000, $diagram->fresh()->data['tables'][0]['x']);
        $this->assertSame(-10000, $diagram->fresh()->data['tables'][0]['y']);
    }

    public function test_drag_acknowledgement_stays_small_for_a_hundred_table_model(): void
    {
        $this->artisan('erd:seed-performance', ['--tables' => '100'])->assertSuccessful();
        $diagram = Diagram::where('name', 'Performance: 100 tables')->firstOrFail();
        // Exercise the large model without paying for its initial HTML render;
        // the Livewire round trip and Renderless contract are checked above.
        $board = new RelationalBoard;
        $board->mount($diagram, new ErToRelationalTransformer);
        $before = $board->tables;
        $id = $before[0]['id'];
        $board->onNodeDragEnd($id, ['x' => 80, 'y' => 300]);
        $events = \Livewire\store($board)->get('dispatched');
        $this->assertCount(1, $events);
        $event = $events[0]->serialize();
        $this->assertSame('flow:updateNode', $event['name']);
        $this->assertSame(['position' => ['x' => 80, 'y' => 300]], $event['params']['changes']);
        $this->assertLessThan(200, strlen(json_encode($event)));
        $saved = $diagram->fresh()->data;
        $this->assertCount(100, $saved['tables']);
        $this->assertCount(99, $saved['foreignKeys']);
        $this->assertEquals(array_slice($before, 1), array_slice($saved['tables'], 1));
        $this->assertSame(80, $saved['tables'][0]['x']);
        $this->assertSame(300, $saved['tables'][0]['y']);
    }

    public function test_relationship_editor_is_only_rendered_when_opened(): void
    {
        [$diagram] = $this->guidedRelationshipFixture();
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram])
            ->assertDontSee('id="structure-title"', false)
            ->call('openStructureEditor')
            ->assertSee('id="structure-title"', false)
            ->assertSee('Describe the relationship')
            ->set('showStructureEditor', false)
            ->assertDontSee('id="structure-title"', false);
    }

    public function test_dragging_across_another_table_updates_only_changed_incident_edges(): void
    {
        $this->artisan('erd:seed-performance', ['--tables' => '3'])->assertSuccessful();
        $diagram = Diagram::where('name', 'Performance: 3 tables')->firstOrFail();
        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram]);
        $id = $board->get('tables')[0]['id'];
        $oldEdges = $board->instance()->buildEdges();
        $board->call('onNodeDragEnd', $id, ['x' => 2000, 'y' => 60]);
        $newEdges = $board->instance()->buildEdges();
        $this->assertNotSame($oldEdges[0]['sourceHandle'], $newEdges[0]['sourceHandle']);
        $this->assertSame($oldEdges[1], $newEdges[1]);
        $board->assertDispatched('erd-sync-drag-edges', edges: [$newEdges[0]])
            ->assertNotDispatched('flow:fromObject');
        $this->assertCount(2, $board->effects['dispatches']);
        $this->assertArrayNotHasKey('html', $board->effects);
    }

    public function test_visual_preferences_are_separate_and_arrange_preserves_structure_and_sql(): void
    {
        $data = json_decode(file_get_contents(__DIR__.'/Fixtures/relational-model.json'), true);
        $diagram = Diagram::create(['name' => 'Views', 'type' => Diagram::TYPE_RELATIONAL, 'data' => $data]);
        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram]);
        $originalTables = $board->get('tables');
        $originalKeys = $board->get('foreignKeys');
        $generator = new \Makermind\Erd4dev\Services\RelationalSqlGenerator;
        $sql = $generator->generate(['dialect' => $board->get('dialect'), 'tables' => $originalTables, 'foreignKeys' => $originalKeys]);
        $board->assertSet('tableView.defaultMode', 'compact');
        foreach ($board->instance()->buildNodes() as $node) $this->assertSame('compact', $node['data']['viewMode']);
        $id = $originalTables[0]['id'];
        $board->call('setTableView', $id, 'full')->assertSet('tableView.overrides.'.$id, 'full');
        $this->assertArrayNotHasKey('html', $board->effects);
        $board->call('setGlobalView', 'keys')->assertSet('tableView.overrides', []);
        $board->call('setViewOption', 'groupParallelRelationships', true);
        $this->assertSame($data['tables'], $diagram->fresh()->data['tables']);
        $this->assertSame($data['foreignKeys'], $diagram->fresh()->data['foreignKeys']);
        $board->call('organizeBoard');
        $this->assertSame($originalKeys, $board->get('foreignKeys'));
        $withoutPositions = fn ($tables) => array_map(function ($table) { unset($table['x'], $table['y']); return $table; }, $tables);
        $this->assertSame($withoutPositions($originalTables), $withoutPositions($board->get('tables')));
        $this->assertSame($sql, $generator->generate(['dialect' => $board->get('dialect'), 'tables' => $board->get('tables'), 'foreignKeys' => $board->get('foreignKeys')]));
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram->fresh()])->assertSet('tableView.defaultMode', 'keys')->assertSet('tableView.groupParallelRelationships', true);
    }

    public function test_performance_fixture_supports_500_tables_without_changing_import_limits(): void
    {
        $this->artisan('erd:seed-performance', ['--tables' => '500'])->assertSuccessful();
        $data = Diagram::where('name', 'Performance: 500 tables')->firstOrFail()->data;
        $this->assertCount(500, $data['tables']); $this->assertCount(499, $data['foreignKeys']);
        $ids = array_column($data['tables'], 'id');
        $this->assertCount(500, array_unique($ids));
        foreach ($data['foreignKeys'] as $key) { $this->assertContains($key['fromTable'], $ids); $this->assertContains($key['toTable'], $ids); }
    }

    public function test_canvas_selection_reveals_neighbors_without_publishing_unloaded_columns_or_losing_edits(): void
    {
        $data = (new \Makermind\Erd4dev\Support\SqlDiagramImporter)->parse(file_get_contents(__DIR__.'/Fixtures/scalable-visualization.sql'), 'sqlite')['relational'];
        $data = \Makermind\Erd4dev\Support\RelationalCanvas::initialSelection($data, ['users'], 'People');
        $diagram = Diagram::create(['name' => 'Focused graph', 'type' => Diagram::TYPE_RELATIONAL, 'data' => $data]);
        $ids = array_column($data['tables'], 'id', 'name');
        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram]);
        $this->assertSame([$ids['users']], array_column($board->get('tables'), 'id'));
        $this->assertCount(1, $board->instance()->buildNodes());
        $this->assertStringNotContainsString('created_by', json_encode($board->get('tables')));
        $board->assertDontSee('created_by')->assertDontSee('reviewer_id');
        $this->assertSame($ids['orders'], $board->instance()->buildNodes()[0]['data']['relatedTables'][0]['id']);
        $before = $diagram->fresh()->data;
        $board->call('revealRelatedTable', $ids['users'], $ids['orders']);
        $this->assertSame([$ids['users'], $ids['orders']], array_column($board->get('tables'), 'id'));
        $this->assertCount(3, $board->instance()->buildEdges());
        $board->call('revealRelatedTable', $ids['users'], $ids['orders']);
        $this->assertCount(2, $board->instance()->buildNodes());
        $board->call('renameTable', $ids['orders'], 'orders_changed');
        $saved = $diagram->fresh()->data;
        $this->assertCount(count($before['tables']), $saved['tables']);
        $this->assertCount(count($before['foreignKeys']), $saved['foreignKeys']);
        $this->assertContains('items', array_column($saved['tables'], 'name'));
        $this->assertContains('orders_changed', array_column($saved['tables'], 'name'));
        $board->call('save');
        $this->assertCount(count($before['tables']), $diagram->fresh()->data['tables']);
        Livewire::test(RelationalBoard::class, ['diagram' => $diagram->fresh()])->assertSet('canvasTableIds', [$ids['users'], $ids['orders']]);
    }

    public function test_one_time_import_lists_tables_and_preserves_unselected_relationships(): void
    {
        Gate::define('erd.access', fn ($user = null) => true);
        config(['erd.ad_hoc_import' => true]);
        Schema::create('focus_people', fn ($table) => $table->id());
        Schema::create('focus_companies', function ($table) { $table->id(); $table->foreignId('person_id')->constrained('focus_people'); });
        $database = DB::connection();
        $manager = DB::partialMock();
        $manager->shouldReceive('connectUsing')->twice()->andReturn($database);
        $base = ['driver' => 'pgsql', 'host' => 'db.example.com', 'username' => 'reader', 'password' => 'private-import-canary',
            'database' => 'example', 'tls' => 'verify', 'hide_laravel' => 1];
        $this->postJson('/erd/import/database', $base + ['action' => 'tables'])->assertOk()
            ->assertJsonFragment(['tables' => ['focus_companies', 'focus_people']])->assertDontSee('private-import-canary')->assertDontSee('person_id');
        $this->postJson('/erd/import/database', $base + ['action' => 'import', 'name' => 'Focused database',
            'table_scope' => 'selected', 'tables' => ['focus_people'], 'table_group_name' => 'People'])
            ->assertOk()->assertJsonStructure(['redirect'])->assertDontSee('private-import-canary');
        $diagram = Diagram::where('name', 'Focused database')->firstOrFail();
        $this->assertContains('focus_companies', array_column($diagram->data['tables'], 'name'));
        $this->assertCount(1, $diagram->data['foreignKeys']);
        $this->assertCount(1, $diagram->data['visualization']['canvas']['tableIds']);
        $this->assertSame('People', $diagram->data['visualization']['canvas']['groups'][0]['name']);
        $this->assertStringNotContainsString('private-import-canary', $diagram->toJson());
    }

    public function test_configured_connection_catalog_and_group_selection_are_validated(): void
    {
        Schema::create('focus_users', fn ($table) => $table->id());
        Schema::create('focus_orders', function ($table) { $table->id(); $table->foreignId('user_id')->constrained('focus_users'); });
        config(['erd.import_connections' => ['testing']]);
        $dashboard = Livewire::test(ProjectDashboard::class)->set('importConnection', 'testing')->call('browseImportTables');
        $this->assertContains('focus_users', $dashboard->get('importTableCatalog'));
        $dashboard->set('importTables', ['focus_users'])->set('importGroupName', 'Account')->set('importProjectName', 'Focused configured')->call('importDatabaseProject');
        $diagram = Diagram::where('name', 'Focused configured')->firstOrFail();
        $this->assertCount(2, $diagram->data['tables']);
        $this->assertCount(1, $diagram->data['visualization']['canvas']['tableIds']);
        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram])->call('openTablePicker');
        $ids = array_column($diagram->data['tables'], 'id', 'name');
        $board->set('canvasDraft', [$ids['focus_users'], $ids['focus_orders']])->set('newTableGroupName', 'Accounts and orders')->call('saveCanvasGroup');
        $this->assertCount(2, $board->get('tableGroups'));
        $board->set('canvasDraft', ['another-project-id'])->call('applyCanvasSelection')->assertHasErrors('canvasDraft');
        $this->assertCount(1, $diagram->fresh()->data['visualization']['canvas']['tableIds']);
        $board->set('canvasDraft', [$ids['focus_orders']])->call('applyCanvasSelection');
        $this->assertSame([$ids['focus_orders']], array_column($board->get('tables'), 'id'));
        $board->call('revealRelatedTable', $ids['focus_orders'], $ids['focus_users']);
        $this->assertCount(2, $board->get('tables'));
    }

    public function test_partial_canvas_delete_targets_the_correct_visible_relationship_and_exports_full_model(): void
    {
        $data = (new \Makermind\Erd4dev\Support\SqlDiagramImporter)->parse(file_get_contents(__DIR__.'/Fixtures/scalable-visualization.sql'), 'sqlite')['relational'];
        $data = \Makermind\Erd4dev\Support\RelationalCanvas::initialSelection($data, ['items', 'order_items']);
        $diagram = Diagram::create(['name' => 'Partial edits', 'type' => Diagram::TYPE_RELATIONAL, 'data' => $data]);
        $board = Livewire::test(RelationalBoard::class, ['diagram' => $diagram]);
        $this->assertCount(5, json_decode($board->instance()->getJsonPreviewProperty(), true)['tables']);
        $edge = $board->instance()->buildEdges()[0];
        $board->call('deleteSelection', [], [$edge['id']]);
        $saved = $diagram->fresh()->data;
        $this->assertCount(5, $saved['tables']);
        $this->assertCount(6, $saved['foreignKeys']);
        $this->assertNotContains($edge['data']['foreignKeyId'], array_column($saved['foreignKeys'], 'id'));
        $this->assertContains($data['foreignKeys'][0]['id'], array_column($saved['foreignKeys'], 'id'));
    }

    public function test_configured_database_selection_rejects_dsn_fragments(): void
    {
        config(['erd.import_connections' => ['testing']]);
        foreach (["app;sslmode=disable", "app' host=elsewhere", "app\n", 'app\\path'] as $name) {
            try { (new DatabaseDiagramImporter)->catalog('testing', $name); $this->fail('Expected invalid database name'); }
            catch (\InvalidArgumentException $error) { $this->assertSame('Choose a valid database name from this connection.', $error->getMessage()); }
        }
    }

}
