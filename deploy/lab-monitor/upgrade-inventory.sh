#!/bin/bash
set -Eeuo pipefail
umask 077
test "$(id -u)" = 0 && test "$#" -ge 1 && test "$#" -le 2
source_root=$(realpath "$1")
import=${2:-}
pilot=/opt/devmcp-lab-monitor
current=$(realpath "$pilot/current")
nginx_include=/etc/nginx/devmcp-lab-monitor.conf
test -r "$current/vendor/autoload.php" && test -r "$nginx_include"

backup=$(mktemp -d /var/backups/devmcp/lab-inventory-XXXXXXXX)
printf '%s\n' "$current" > "$backup/previous-release"
cp -p "$nginx_include" "$backup/nginx.conf"
mariadb-dump --single-transaction --quick devmcp_distributed T_SITE T_ZONE T_EQUIPMENT T_EQUIPMENTTYPE T_RELATION T_RELATIONTYPE T_INTERFACE T_PLAN T_PLANITEM T_METRICTYPE T_ALERTRULE | gzip -c > "$backup/inventory.sql.gz"
gzip -t "$backup/inventory.sql.gz"
if mariadb -NB -e "SHOW TABLES LIKE 'T_BRAND'" devmcp_distributed | grep -qx T_BRAND; then
    mariadb-dump --single-transaction --quick devmcp_distributed T_BRAND | gzip -c > "$backup/brands.sql.gz"
fi
if mariadb -NB -e "SHOW TABLES LIKE 'T_DEVICEENROLLMENT'" devmcp_distributed | grep -qx T_DEVICEENROLLMENT; then
    mariadb-dump --single-transaction --quick devmcp_distributed T_DEVICEENROLLMENT | gzip -c > "$backup/device-enrollment.sql.gz"
fi

stage=$(mktemp -d "$pilot/release.XXXXXXXX")
chmod 0755 "$stage"
cp -a "$source_root"/{bin,database,public,src} "$stage/"
cp -a "$current/vendor" "$stage/"
ln -s "$(realpath "$current/socle-assets")" "$stage/socle-assets"
find "$stage/src/LabMonitor" "$stage/public/labMonitor" -name '*.php' -print0 | xargs -0 -n1 php -l
php -l "$stage/bin/import-lab-inventory"
mariadb devmcp_distributed < "$stage/database/lab-monitor/006_operational_inventory.sql"
mariadb devmcp_telemetry < "$stage/database/lab-monitor/007_proxmox_observation.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/003_catalogues.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/008_alert_catalogue.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/009_interface_counters.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/010_brands.sql"
php "$stage/bin/migrate-lab-brands"
mariadb devmcp_distributed < "$stage/database/lab-monitor/011_device_enrollment.sql"
mariadb devmcp_telemetry < "$stage/database/lab-monitor/012_device_location.sql"
mariadb devmcp_telemetry < "$stage/database/lab-monitor/013_device_collection.sql"
if ! mariadb -NB -e "SHOW COLUMNS FROM T_METRICSAMPLE LIKE 'MTS_DT_CREATION'" devmcp_telemetry | grep -q '^MTS_DT_CREATION'; then
    mariadb-dump --single-transaction --quick devmcp_telemetry | gzip -c > "$backup/telemetry-before-creation-trace.sql.gz"
    gzip -t "$backup/telemetry-before-creation-trace.sql.gz"
fi
mariadb devmcp_telemetry < "$stage/database/lab-monitor/014_telemetry_creation_trace.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/015_device_enrollment_creation_trace.sql"
if ! mariadb -NB -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='devmcp_telemetry' AND COLUMN_NAME REGEXP '^[A-Z]{3}_(N_MID|DT_SUPPRESSION|CH_SUPPRESSION)$' AND BINARY TABLE_NAME LIKE 'T\_%'" | grep -qxE '36|39'; then
    mariadb-dump --single-transaction --quick devmcp_telemetry | gzip -c > "$backup/telemetry-before-structure.sql.gz"
    gzip -t "$backup/telemetry-before-structure.sql.gz"
fi
if ! mariadb -NB -e "SHOW COLUMNS FROM T_PROJECTREGISTRYSTATE LIKE 'PRS_N_MID'" devmcp_distributed | grep -q '^PRS_N_MID'; then
    mariadb-dump --single-transaction --quick devmcp_distributed T_PROJECTREGISTRYSTATE | gzip -c > "$backup/project-registry-state.sql.gz"
    gzip -t "$backup/project-registry-state.sql.gz"
fi
mariadb devmcp_telemetry < "$stage/database/lab-monitor/016_telemetry_structure.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/017_distributed_structure.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/018_alert_rules.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/019_service_alert_rules.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/020_check.sql"
mariadb devmcp_telemetry < "$stage/database/lab-monitor/021_check_state.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/022_check_alert_rules.sql"
mariadb devmcp_distributed < "$stage/database/lab-monitor/023_view.sql"
if test -f /etc/devmcp-lab-retention.php; then
    mariadb -e "GRANT SELECT, DELETE ON devmcp_telemetry.T_DEVICECOLLECTION TO 'devmcp_lab_retention'@'localhost'"
fi
bash "$source_root/deploy/lab-monitor/ensure-enrollment-key.sh"
if test -n "$import"; then php "$stage/bin/import-lab-inventory" "$import"; fi
runuser -u www-data -- php -r '
require $argv[1]."/vendor/autoload.php";
$c=require "/etc/devmcp-admin/lab-monitor.php";
$c["history_key"]=require "/etc/devmcp-admin/lab-monitor-history.php";
$j=\Cowprod\DevMcp\LabMonitor\Topology::snapshot($c);
if (!$j["nodes"] || !$j["centre"]) exit(1);
echo count($j["sites"])," groupes, ",count($j["nodes"])," fiches, ",count($j["relations"])," relations",PHP_EOL;
' "$stage"

restore() {
    cp -p "$backup/nginx.conf" "$nginx_include"
    ln -s "$current" "$pilot/.inventory-return.$$"
    mv -Tf "$pilot/.inventory-return.$$" "$pilot/current"
    nginx -t && systemctl reload php8.3-fpm && systemctl reload nginx
}
trap restore ERR
install -m 0644 "$source_root/deploy/lab-monitor/nginx.conf" "$nginx_include"
nginx -t
ln -s "$stage" "$pilot/.inventory-next.$$"
mv -Tf "$pilot/.inventory-next.$$" "$pilot/current"
systemctl reload php8.3-fpm
systemctl reload nginx
systemctl is-active --quiet nginx php8.3-fpm devmcp-tunnel
trap - ERR
bash "$source_root/deploy/lab-monitor/install-mcp-snapshot.sh"
echo "Inventaire Lab Monitor déployé. Sauvegarde $backup"
