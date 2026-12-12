<?php

namespace Makermind\Erd4dev\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Makermind\Erd4dev\Models\Diagram;
use Makermind\Erd4dev\Support\DatabaseDiagramImporter;
use Makermind\Erd4dev\Support\LaravelTableFilter;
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
        $validator = validator($request->all(), [
            'action' => 'required|in:test,list,import',
            'driver' => 'required|in:mysql,pgsql',
            'host' => ['required', 'max:253', 'regex:/\A[a-zA-Z0-9.:-]+\z/'],
            'port' => 'nullable|integer|between:1,65535',
            'database' => ['required_if:action,import', 'nullable', 'max:128', 'regex:/\A[^;\'\\\\\x00-\x1f]+\z/'],
            'username' => 'required|string|max:128',
            'password' => 'nullable|string|max:16384',
            'name' => 'required_if:action,import|nullable|string|max:120',
            'hide_laravel' => 'nullable|boolean',
            'tls' => 'required|in:disabled,require,verify,custom,mutual',
            'ca' => 'required_if:tls,custom,mutual|nullable|file|max:64',
            'cert' => 'required_if:tls,mutual|nullable|file|max:64',
            'key' => 'required_if:tls,mutual|nullable|file|max:64',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $input = $validator->validated();
        $postgres = $input['driver'] === 'pgsql';
        if (! $postgres && $input['tls'] === 'require') {
            return response()->json(['error' => 'Use verified TLS with MySQL / MariaDB. Upload a CA or use the system trust store.'], 422);
        }

        $name = 'erd_import_'.bin2hex(random_bytes(12));
        $files = [];
        $stage = 'connection';
        try {
            $config = [
                'driver' => $input['driver'],
                'host' => $input['host'],
                'port' => $input['port'] ?? ($postgres ? 5432 : 3306),
                'database' => $input['database'] ?? ($postgres ? 'postgres' : ''),
                'username' => $input['username'],
                'password' => $input['password'] ?? '',
                'charset' => $postgres ? 'utf8' : 'utf8mb4',
                'options' => [\PDO::ATTR_TIMEOUT => 5],
            ];
            if (! $postgres && $input['tls'] !== 'disabled') {
                $config['options'][\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
                $config['options'][\PDO::MYSQL_ATTR_SSL_CA] = '/etc/ssl/certs/ca-certificates.crt';
            }
            if ($postgres) {
                if ($input['tls'] === 'verify') {
                    $config['sslrootcert'] = '/etc/ssl/certs/ca-certificates.crt';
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
                $path = tempnam(sys_get_temp_dir(), 'erd-tls-');
                if ($path === false) {
                    throw new RuntimeException('Could not prepare TLS material.');
                }
                $files[] = $path;
                if (! chmod($path, 0600) || file_put_contents($path, $contents) === false) {
                    throw new RuntimeException('Could not prepare TLS material.');
                }
                if ($postgres) {
                    $config[$setting] = $path;
                } else {
                    $option = match ($field) {
                        'ca' => \PDO::MYSQL_ATTR_SSL_CA,
                        'cert' => \PDO::MYSQL_ATTR_SSL_CERT,
                        'key' => \PDO::MYSQL_ATTR_SSL_KEY,
                    };
                    $config['options'][$option] = $path;
                }
            }

            $connection = DB::connectUsing($name, $config);
            $connection->getPdo();
            if (! $postgres && $input['tls'] !== 'disabled') {
                $cipher = $connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
                if (empty($cipher->Value)) {
                    throw new RuntimeException('TLS was not negotiated.');
                }
            }

            if ($input['action'] === 'list') {
                $rows = $connection->select($postgres
                    ? "select datname as name from pg_database where datallowconn and not datistemplate and has_database_privilege(datname, 'CONNECT') order by datname limit 250"
                    : 'select schema_name as name from information_schema.schemata order by schema_name limit 250');

                return response()->json(['databases' => array_column($rows, 'name')]);
            }
            if ($input['action'] === 'test') {
                return response()->json(['message' => 'Connection successful.']);
            }

            $stage = 'metadata';
            try {
                $data = $importer->importConnection($connection, $input['database']);
            } catch (\InvalidArgumentException $exception) {
                // Only importer validation messages are safe to expose; never raw driver exceptions.
                return response()->json(['error' => 'Schema import failed: '.$exception->getMessage()], 422);
            }
            if ($input['hide_laravel'] ?? false) {
                try {
                    $data = (new LaravelTableFilter)->snapshot($data);
                } catch (\InvalidArgumentException $exception) {
                    return response()->json(['error' => $exception->getMessage()], 422);
                }
            }
            $stage = 'save';
            $diagram = Diagram::create([
                'name' => trim($input['name']),
                'type' => Diagram::TYPE_RELATIONAL,
                'data' => $data,
            ]);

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
}
