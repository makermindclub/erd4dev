#!/bin/sh
# Usage: sh tests/docker-smoke.sh IMAGE [PORT]
set -eu
image="${1:?Supply the image to test}"
port="${2:-18080}"
name="erd4dev-smoke-$$"
volume="$name-data"
cleanup() {
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker volume rm "$volume" >/dev/null 2>&1 || true
}
trap cleanup EXIT
docker run -d --name "$name" -p "127.0.0.1:$port:8000" -v "$volume:/var/lib/erd4dev" "$image" >/dev/null
ready() {
    attempts=0
    until curl --fail --silent "http://127.0.0.1:$port/erd" -o /dev/null; do
        attempts=$((attempts + 1))
        if [ "$attempts" -ge 60 ]; then docker logs "$name"; return 1; fi
        sleep 1
    done
}
ready
docker exec "$name" php --ri mysqlnd | grep -q auth_plugin_mysql_clear_password
docker exec "$name" php -r '
foreach (["mysql", "pgsql", "sqlite", "sqlsrv"] as $driver) {
    if (!in_array($driver, PDO::getAvailableDrivers(), true)) throw new RuntimeException("Missing PDO driver: ".$driver);
}
if (!is_readable("/usr/local/share/erd4dev/rds-global-bundle.pem")) exit(1);
if (!extension_loaded("oci8") || !function_exists("oci_client_version")) exit(1);
if (!class_exists("Yajra\\Oci8\\Oci8ServiceProvider")) {
    require "/app/vendor/autoload.php";
    if (!class_exists("Yajra\\Oci8\\Oci8ServiceProvider")) exit(1);
}
$db = new PDO("sqlite:/var/lib/erd4dev/database.sqlite");
$db->exec("CREATE TABLE smoke_persistence (id INTEGER PRIMARY KEY)");
$db->exec("INSERT INTO smoke_persistence VALUES (42)");
if (file_exists("/app/.env")) exit(1);
if (!$db->query("SELECT name FROM sqlite_master WHERE name = '\''erd_diagrams'\''")->fetchColumn()) exit(1);
'
key_before="$(docker exec "$name" sha256sum /var/lib/erd4dev/app.key)"
docker rm -f "$name" >/dev/null
docker run -d --name "$name" -p "127.0.0.1:$port:8000" -v "$volume:/var/lib/erd4dev" "$image" >/dev/null
ready
test "$key_before" = "$(docker exec "$name" sha256sum /var/lib/erd4dev/app.key)"
docker exec "$name" php -r '
$db = new PDO("sqlite:/var/lib/erd4dev/database.sqlite");
exit($db->query("SELECT id FROM smoke_persistence")->fetchColumn() == 42 ? 0 : 1);
'
echo 'PASS: dashboard, migrations, independent key and database survive container replacement.'
