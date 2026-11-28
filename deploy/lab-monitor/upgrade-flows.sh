#!/bin/bash
set -Eeuo pipefail
umask 077
test "$(id -u)" = 0 && test "$#" -eq 1
source_root=$(realpath "$1")
pilot=/opt/devmcp-lab-monitor
current=$(realpath "$pilot/current")
nginx_include=/etc/nginx/devmcp-lab-monitor.conf
test -r "$current/vendor/autoload.php" && test -r "$nginx_include"

backup=$(mktemp -d /var/backups/devmcp/lab-flows-XXXXXXXX)
printf '%s\n' "$current" > "$backup/previous-release"
cp -p "$nginx_include" "$backup/nginx.conf"
mariadb-dump --single-transaction --quick devmcp_distributed T_METRICTYPE | gzip -c > "$backup/metric-type.sql.gz"
gzip -t "$backup/metric-type.sql.gz"

stage=$(mktemp -d "$pilot/release.XXXXXXXX")
chmod 0755 "$stage"
cp -a "$source_root"/{bin,database,public,src} "$stage/"
cp -a "$current/vendor" "$stage/"
ln -s "$(realpath "$current/socle-assets")" "$stage/socle-assets"
find "$stage/src/LabMonitor" "$stage/public/labMonitor" -name '*.php' -print0 | xargs -0 -n1 php -l
mariadb devmcp_distributed < "$stage/database/lab-monitor/003_catalogues.sql"
# Check both read projections before making the new endpoints available.
runuser -u www-data -- php -r '
require $argv[1]."/vendor/autoload.php";
$c=require "/etc/devmcp-admin/lab-monitor.php";
$j=\Cowprod\DevMcp\LabMonitor\Flows::snapshot($c);
echo "Projection active, ",count($j["jobs"])," tâches récentes",PHP_EOL;
' "$stage"

restore() {
    cp -p "$backup/nginx.conf" "$nginx_include"
    ln -s "$current" "$pilot/.flows-return.$$"
    mv -Tf "$pilot/.flows-return.$$" "$pilot/current"
    nginx -t && systemctl reload php8.3-fpm && systemctl reload nginx
}
trap restore ERR
install -m 0644 "$source_root/deploy/lab-monitor/nginx.conf" "$nginx_include"
nginx -t
ln -s "$stage" "$pilot/.flows-next.$$"
mv -Tf "$pilot/.flows-next.$$" "$pilot/current"
systemctl reload php8.3-fpm
systemctl reload nginx
trap - ERR
echo "Flux Lab Monitor déployés. Sauvegarde $backup"
