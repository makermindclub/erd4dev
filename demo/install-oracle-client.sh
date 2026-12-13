#!/bin/sh
set -eu
# Oracle Instant Client Basic preserves the complete charset support. Both
# architecture archives and the SDK are pinned to Oracle's published SHA-256.
arch="${1:-$(dpkg --print-architecture)}"
case "$arch" in
    amd64)
        oracle_arch=x64
        basic_sha=cab59aa3b411b3b50898e456fa9aabfe48d67e25cbc1bb23303800390ce7de26
        sdk_sha=75b7b72c378693eca8f3e0502f2d035612baec43be1e75760839cc87c437fb01
        ;;
    arm64)
        oracle_arch=arm64
        basic_sha=688df426cabb4e5945e8409ae022acd16b92ff06582c8d93af2f41e3fb9a42f3
        sdk_sha=8a7797a5cc72392eb453f28dd5329ae23133cefd51915147cf6631812684a7b2
        ;;
    *) echo "Unsupported Oracle client architecture: $arch" >&2; exit 1 ;;
esac
apt-get update
apt-get install -y --no-install-recommends libaio1t64 libnsl2
mkdir -p /opt/oracle
for package in basic sdk; do
    curl -fsSL "https://download.oracle.com/otn_software/linux/instantclient/2326400/instantclient-${package}-linux.${oracle_arch}-23.26.4.0.0.zip" -o "/tmp/oracle-${package}.zip"
done
printf '%s  /tmp/oracle-basic.zip\n%s  /tmp/oracle-sdk.zip\n' "$basic_sha" "$sdk_sha" | sha256sum -c -
unzip -q /tmp/oracle-basic.zip -d /opt/oracle
unzip -q -o /tmp/oracle-sdk.zip -d /opt/oracle
ln -s /opt/oracle/instantclient_* /opt/oracle/instantclient
# Debian 13's time64 transition renamed the soname; Oracle still links .so.1.
multiarch="$(dpkg-architecture -qDEB_HOST_MULTIARCH)"
if [ ! -e "/usr/lib/$multiarch/libaio.so.1" ]; then
    ln -s "/usr/lib/$multiarch/libaio.so.1t64" "/usr/lib/$multiarch/libaio.so.1"
fi
printf '/opt/oracle/instantclient\n' > /etc/ld.so.conf.d/oracle-instantclient.conf
ldconfig
printf 'instantclient,/opt/oracle/instantclient\n' | pecl install oci8-3.4.1
docker-php-ext-enable oci8
rm /tmp/oracle-basic.zip /tmp/oracle-sdk.zip
rm -rf /var/lib/apt/lists/* /tmp/pear
