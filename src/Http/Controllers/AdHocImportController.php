<?php

namespace Makermind\Erd4dev\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Makermind\Erd4dev\Models\Diagram;
use Makermind\Erd4dev\Support\DatabaseDiagramImporter;
use Makermind\Erd4dev\Support\LaravelTableFilter;
use Makermind\Erd4dev\Support\RelationalCanvas;
use RuntimeException;
use Throwable;

final class AdHocImportController
{
    public function show()
    {
        abort_unless(config('erd.ad_hoc_import'), 404);

        return response()->view('erd::ad-hoc-import')->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function store(Request $request, DatabaseDiagramImporter $importer)
    {
        abort_unless(config('erd.ad_hoc_import'), 404);

        return $this->execute($request, $importer)->header('Cache-Control', 'no-store, private');
    }

    private function execute(Request $request, DatabaseDiagramImporter $importer)
    {
        $sqlite = $request->input('driver') === 'sqlite';
        $oracle = $request->input('driver') === 'oracle';
        $validator = validator($request->all(), [
            'action' => 'required|in:test,list,tables,import',
            'table_scope' => 'nullable|in:all,selected',
            'tables' => 'nullable|array|max:250',
            'tables.*' => 'string|max:512',
            'table_group_name' => 'nullable|string|max:60',
            'driver' => 'required|in:mysql,mariadb,pgsql,sqlsrv,sqlite,aurora-mysql,oracle',
            'host' => ['required_unless:driver,sqlite', 'nullable', 'string', 'max:253', 'regex:/\A[a-zA-Z0-9.:-]+\z/'],
            'port' => 'nullable|integer|between:1,65535',
            'database' => [Rule::requiredIf($oracle || (! $sqlite && in_array($request->input('action'), ['tables', 'import'], true))), 'nullable', 'max:128', ($oracle ? 'regex:/\A[a-zA-Z0-9._-]+\z/' : 'regex:/\A[^;\'\\\\\x00-\x1f]+\z/')],
            'username' => 'required_unless:driver,sqlite|nullable|string|max:128',
            'password' => 'nullable|string|max:16384',
            'auth_mode' => 'nullable|in:password,iam',
            'sqlite_file' => 'required_if:driver,sqlite|nullable|file|max:51200',
            'name' => 'required_if:action,import|nullable|string|max:120',
            'hide_laravel' => 'nullable|boolean',
            'tls' => 'required_unless:driver,sqlite|nullable|in:disabled,require,verify,aws,custom,mutual',
            'ca' => 'required_if:tls,custom,mutual|nullable|file|max:64',
            'cert' => 'required_if:tls,mutual|nullable|file|max:64',
            'key' => 'required_if:tls,mutual|nullable|file|max:64',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $input = $validator->validated();
        $postgres = $input['driver'] === 'pgsql';
        $sqlserver = $input['driver'] === 'sqlsrv';
        $mysql = in_array($input['driver'], ['mysql', 'mariadb', 'aurora-mysql'], true);
        $input['tls'] = $sqlite ? 'disabled' : $input['tls'];
        if (($input['driver'] === 'aurora-mysql' || ($input['auth_mode'] ?? '') === 'iam')
            && ! in_array($input['tls'], ['verify', 'aws', 'custom', 'mutual'], true)) {
            return response()->json(['error' => 'Aurora and IAM connections require verified TLS.'], 422);
        }
        if (($input['auth_mode'] ?? '') === 'iam' && ! in_array($input['driver'], ['mysql', 'mariadb', 'pgsql', 'aurora-mysql'], true)) {
            return response()->json(['error' => 'IAM tokens are supported for MySQL, MariaDB, Aurora MySQL and PostgreSQL only.'], 422);
        }
        if ($oracle && ! in_array($input['tls'], ['verify', 'disabled'], true)) {
            return response()->json(['error' => 'Oracle uses verified TCPS with the system trust store or a server-mounted wallet.'], 422);
        }
        if ($sqlserver && ! in_array($input['tls'], ['verify', 'require', 'disabled'], true)) {
            return response()->json(['error' => 'SQL Server uses the system CA store. Install private CAs in the container trust store.'], 422);
        }
        if ($mysql && $input['tls'] === 'require') {
            return response()->json(['error' => 'Use verified TLS with MySQL / MariaDB. Upload a CA or use the system trust store.'], 422);
        }

        $name = 'erd_import_'.bin2hex(random_bytes(12));
        $files = [];
        $stage = 'connection';
        try {
            $config = [
                'driver' => $input['driver'] === 'aurora-mysql' ? 'mysql' : $input['driver'],
                'host' => $input['host'] ?? '',
                'port' => $input['port'] ?? ($postgres ? 5432 : ($sqlserver ? 1433 : 3306)),
                'database' => $input['database'] ?? ($postgres ? 'postgres' : ($sqlserver ? 'master' : '')),
                'username' => $input['username'] ?? '',
                'password' => $input['password'] ?? '',
                'charset' => $mysql ? 'utf8mb4' : 'utf8',
                'options' => [\PDO::ATTR_TIMEOUT => 5],
            ];
            if ($sqlite) {
                $upload = $input['sqlite_file'];
                if (file_get_contents($upload->getPathname(), false, null, 0, 16) !== "SQLite format 3\0") {
                    return response()->json(['error' => 'Upload a valid SQLite database file.'], 422);
                }
                $path = $this->temporaryCopy($upload, 'erd-sqlite-', $files);
                $flags = defined('Pdo\\Sqlite::ATTR_OPEN_FLAGS') ? constant('Pdo\\Sqlite::ATTR_OPEN_FLAGS') : \PDO::SQLITE_ATTR_OPEN_FLAGS;
                $readOnly = defined('Pdo\\Sqlite::OPEN_READONLY') ? constant('Pdo\\Sqlite::OPEN_READONLY') : \PDO::SQLITE_OPEN_READONLY;
                $config = ['driver' => 'sqlite', 'database' => $path, 'pragmas' => ['query_only' => 1, 'trusted_schema' => 0], 'options' => [$flags => $readOnly]];
            }
            if ($sqlserver) {
                $config['options'] = [];
                $config['encrypt'] = $input['tls'] === 'disabled' ? 'no' : 'yes';
                $config['trust_server_certificate'] = $input['tls'] === 'require' ? 'true' : 'false';
                $config['login_timeout'] = 5;
                $config['pooling'] = false;
            }
            if ($oracle) {
                $port = $input['port'] ?? 1521;
                $protocol = $input['tls'] === 'disabled' ? 'TCP' : 'TCPS';
                $wallet = config('erd.oracle_wallet') ?: 'SYSTEM';
                if ($wallet !== 'SYSTEM' && (! is_dir($wallet) || preg_match('/[()\\x00-\\x1f]/', $wallet))) {
                    return response()->json(['error' => 'The configured Oracle wallet directory is unavailable or invalid.'], 422);
                }
                $security = $protocol === 'TCPS' ? '(SECURITY=(SSL_SERVER_DN_MATCH=YES)(WALLET_LOCATION='.$wallet.'))' : '';
                $config = ['driver' => 'oracle', 'host' => $input['host'], 'port' => $port, 'database' => $input['database'],
                    'service_name' => $input['database'], 'username' => $input['username'], 'password' => $input['password'] ?? '',
                    'charset' => 'AL32UTF8', 'skip_session_vars' => true, 'options' => [\PDO::ATTR_PERSISTENT => false],
                    'tns' => '(DESCRIPTION=(CONNECT_TIMEOUT=5)(TRANSPORT_CONNECT_TIMEOUT=5)(ADDRESS=(PROTOCOL='.$protocol.')(HOST='.$input['host'].')(PORT='.$port.'))(CONNECT_DATA=(SERVICE_NAME='.$input['database'].'))'.$security.')'];
            }
            $caBundle = $input['tls'] === 'aws' ? config('erd.rds_ca_bundle') : '/etc/ssl/certs/ca-certificates.crt';
            if ($input['tls'] === 'aws' && ! is_readable($caBundle)) {
                return response()->json(['error' => 'The AWS CA bundle is not installed. Upload a custom CA or configure ERD_RDS_CA_BUNDLE.'], 422);
            }
            if ($mysql && $input['tls'] !== 'disabled') {
                $config['options'][self::mysqlOption('SSL_VERIFY_SERVER_CERT')] = true;
                $config['options'][self::mysqlOption('SSL_CA')] = $caBundle;
            }
            if ($postgres) {
                if (in_array($input['tls'], ['verify', 'aws'], true)) {
                    $config['sslrootcert'] = $caBundle;
                }
                $config['sslmode'] = match ($input['tls']) {
                    'disabled' => 'disable',
                    'require' => 'require',
                    default => 'verify-full',
                };
            }
            $certificates = match ($input['tls']) {
                'custom' => ['ca' => 'sslrootcert'],
                'mutual' => ['ca' => 'sslrootcert', 'cert' => 'sslcert', 'key' => 'sslkey'],
                default => [],
            };
            foreach ($certificates as $field => $setting) {
                $contents = file_get_contents($input[$field]->getPathname());
                $valid = $field === 'key' ? @openssl_pkey_get_private($contents) : @openssl_x509_read($contents);
                if ($valid === false) {
                    return response()->json(['error' => 'Upload valid PEM certificates and an unencrypted PEM private key.'], 422);
                }
                $path = $this->temporaryCopy($input[$field], 'erd-tls-', $files);
                if ($postgres) {
                    $config[$setting] = $path;
                } else {
                    $config['options'][self::mysqlOption(match ($field) {
                        'ca' => 'SSL_CA', 'cert' => 'SSL_CERT', 'key' => 'SSL_KEY',
                    })] = $path;
                }
            }

            $connection = DB::connectUsing($name, $config);
            $connection->getPdo();
            if ($mysql && $input['tls'] !== 'disabled') {
                $cipher = $connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
                if (empty($cipher->Value)) {
                    throw new RuntimeException('TLS was not negotiated.');
                }
            }
            if ($input['action'] === 'tables') {
                $names = $importer->catalogConnection($connection);
                if ($input['hide_laravel'] ?? false) $names = array_values(array_filter($names, fn ($name) => !(new LaravelTableFilter)->isInternal($name)));
                return response()->json(['tables' => $names]);
            }
            if ($input['action'] === 'list') {
                if ($oracle) {
                    return response()->json(['error' => 'Enter the Oracle service/PDB name; service discovery is not supported.'], 422);
                }
                if ($sqlite) {
                    return response()->json(['databases' => ['Uploaded SQLite database']]);
                }
                $rows = $connection->select($sqlserver
                    ? 'select top (250) name from sys.databases where state = 0 and HAS_DBACCESS(name) = 1 order by name'
                    : ($postgres
                        ? "select datname as name from pg_database where datallowconn and not datistemplate and has_database_privilege(datname, 'CONNECT') order by datname limit 250"
                        : 'select schema_name as name from information_schema.schemata order by schema_name limit 250'));

                return response()->json(['databases' => array_column($rows, 'name')]);
            }
            if ($input['action'] === 'test') {
                return response()->json(['message' => 'Connection successful.']);
            }

            $stage = 'metadata';
            try {
                $data = $importer->importConnection($connection, $sqlite ? 'SQLite upload' : $input['database']);
            } catch (\InvalidArgumentException $exception) {
                return response()->json(['error' => 'Schema import failed: '.$exception->getMessage()], 422);
            }
            if ($input['hide_laravel'] ?? false) {
                try {
                    $data = (new LaravelTableFilter)->snapshot($data);
                } catch (\InvalidArgumentException $exception) {
                    return response()->json(['error' => $exception->getMessage()], 422);
                }
            }
            if (($input['table_scope'] ?? 'all') === 'selected') {
                try { $data = RelationalCanvas::initialSelection($data, $input['tables'] ?? [], $input['table_group_name'] ?? ''); }
                catch (\InvalidArgumentException $error) { return response()->json(['error' => $error->getMessage()], 422); }
            }
            $stage = 'save';
            $diagram = Diagram::create(['name' => trim($input['name']), 'type' => Diagram::TYPE_RELATIONAL, 'data' => $data]);

            return response()->json(['redirect' => route('erd.boards.relational', $diagram)]);
        } catch (Throwable) {
            $message = match ($stage) {
                'metadata' => 'The connection succeeded, but schema metadata could not be read. Check metadata read permissions and supported database features.',
                'save' => 'The schema was read, but the project could not be saved. Check diagram storage availability.',
                default => 'The operation failed. Check the connection settings, TLS files and database permissions.',
            };
            return response()->json(['error' => $message], 422);
        } finally {
            DB::purge($name);
            foreach ($files as $path) {
                unlink($path);
            }
        }
    }

    private function temporaryCopy(UploadedFile $upload, string $prefix, array &$files): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        if ($path === false) {
            throw new RuntimeException('Could not prepare temporary file.');
        }
        $files[] = $path;
        if (! chmod($path, 0600) || ! copy($upload->getPathname(), $path)) {
            throw new RuntimeException('Could not prepare temporary file.');
        }

        return $path;
    }

    private static function mysqlOption(string $name): int
    {
        $modern = 'Pdo\\Mysql::ATTR_'.$name;

        return defined($modern) ? constant($modern) : constant('PDO::MYSQL_ATTR_'.$name);
    }
}
