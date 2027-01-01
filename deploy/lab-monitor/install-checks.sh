#!/bin/bash
# Install the tests (ping, port, URL), the inventory changes through MCP and the views for screens, then deploy Lab Monitor. Run with sudo.
#   install-checks.sh SOURCE          install or update
#   install-checks.sh SOURCE --remove stop the tests and refuse changes through MCP; the address of the screens closes; the records stay
set -Eeuo pipefail
umask 022
test "$(id -u)" = 0 && [[ $# -eq 1 || ( $# -eq 2 && $2 == --remove ) ]]
source_root=$(realpath "$1")
units=$source_root/deploy/lab-monitor
names=(devmcp-lab-check.service devmcp-lab-check.timer devmcp-lab-operator.socket devmcp-lab-operator@.service)
if [[ ${2:-} == --remove ]]; then
    systemctl disable --now devmcp-lab-check.timer devmcp-lab-operator.socket 2>/dev/null || true
    for name in "${names[@]}"; do rm -f "/etc/systemd/system/$name"; done
    systemctl daemon-reload
    rm -f /etc/nginx/sites-enabled/devmcp-lab-view.conf
    nginx -t -q && systemctl reload nginx
    echo "Tests, modifications par MCP et adresse des écrans arrêtés."
    exit 0
fi
getent group devmcp >/dev/null
# New tables only: nothing existing is changed.
mariadb devmcp_distributed < "$source_root/database/lab-monitor/020_check.sql"
mariadb devmcp_telemetry < "$source_root/database/lab-monitor/021_check_state.sql"
mariadb devmcp_distributed < "$source_root/database/lab-monitor/023_view.sql"
# The accounts already used by Lab Monitor: read for one, read and write without DELETE for the other.
mapfile -t accounts < <(php -r '
$c=require "/etc/devmcp-admin/lab-monitor.php";
foreach (["business_read","business_write"] as $k) {
    $db=new PDO($c[$k]["dsn"],$c[$k]["username"],$c[$k]["password"]);
    [$user,$host]=explode("@",$db->query("SELECT CURRENT_USER()")->fetchColumn(),2);
    echo $db->quote($user),"@",$db->quote($host),PHP_EOL;
}')
test "${#accounts[@]}" = 2
for table in T_CHECK T_VIEW T_VIEWITEM; do
    mariadb -e "GRANT SELECT ON devmcp_distributed.$table TO ${accounts[0]}; GRANT SELECT, INSERT, UPDATE ON devmcp_distributed.$table TO ${accounts[1]}"
done
bash "$units/install-deploy-command.sh" "$source_root"
for name in "${names[@]}"; do install -o root -g root -m 0644 "$units/$name" "/etc/systemd/system/$name"; done
systemctl daemon-reload
systemctl start devmcp-lab-check.service
systemctl enable --now devmcp-lab-check.timer devmcp-lab-operator.socket
# The MCP account must reach the service, which must refuse an unknown action without writing anything.
runuser -u devmcp -- php -r '
$s=stream_socket_client("unix:///run/devmcp-lab-operator.sock",$n,$e,3);
if (!$s) { fwrite(STDERR,$e.PHP_EOL); exit(1); }
stream_set_timeout($s,15); fwrite($s,"{\"action\":\"test\"}\n"); $a=json_decode((string)fgets($s),true);
exit(($a["error"]??"")==="Action inconnue."?0:1);'
echo "Tests et modifications par MCP en service."

listen=$(php -r '$c=@include "/etc/devmcp-admin/lab-monitor-zerotier.php"; echo is_array($c)?($c["listen_ipv4"]??""):"";')
[[ $listen =~ ^[0-9.]+$ ]]
site=/etc/nginx/sites-available/devmcp-lab-view.conf
sed "s/__LISTEN__/$listen/" "$units/nginx-view.conf" > "$site"
ln -sfn "$site" /etc/nginx/sites-enabled/devmcp-lab-view.conf
if ! nginx -t -q; then rm -f /etc/nginx/sites-enabled/devmcp-lab-view.conf; echo "Adresse des écrans refusée par nginx et retirée" >&2; exit 1; fi
systemctl reload nginx
sleep 1
code() { curl -sS -m 10 -o /dev/null -w '%{http_code}' "http://$listen:8790$1"; }
# Only the views answer on this port: neither the map nor the administration.
test "$(code /)" = 404 && test "$(code /lab-monitor/topology)" = 404 && test "$(code /aaaaaaaaaaaaaaaaaaaaaaaaaa)" = 404
test "$(code /lab-monitor/view.js)" = 200
echo "Écrans en service sur http://$listen:8790/ (à publier par le reverse proxy)."
