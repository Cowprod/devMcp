#!/bin/sh
set -eu
cd /opt/devmcp/distribution
# Apply only to the central host on the designated ZeroTier network.
ip -o -4 addr show | grep -Eq '^[0-9]+: zt[^ ]+ +inet 192\.168\.194\.189/' || exit 0
test -d /var/lib/devmcp-ios-artifacts
runuser -u www-data -- test -r /var/lib/devmcp-ios-artifacts
if ! /usr/bin/python3 -c 'import aiohttp' 2>/dev/null; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends --no-remove python3-aiohttp
fi
runuser -u www-data -- /usr/bin/python3 -B -m unittest -q test_distribution
name=devmcp-distribution
if ! id "$name" >/dev/null 2>&1; then
    useradd --system --user-group --no-create-home --shell /usr/sbin/nologin "$name"
fi
install -d -m 2750 -o www-data -g "$name" /var/lib/devmcp-distribution
printf '%s\n' ZT_BIND=192.168.194.189 ZT_PROXY=192.168.194.55 > /etc/devmcp/distribution.env
chmod 0600 /etc/devmcp/distribution.env
for unit in devmcp-distribution.service devmcp-publish.service devmcp-publish.timer devmcp-distribution-control.socket devmcp-distribution-control@.service; do
    install -m 0644 "$unit" "/etc/systemd/system/$unit"
done
systemctl daemon-reload
systemctl enable --now devmcp-distribution-control.socket devmcp-publish.timer devmcp-distribution.service
systemctl restart devmcp-distribution.service
sleep 2
systemctl is-active --quiet devmcp-distribution.service
